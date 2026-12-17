<?php
/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes**********************************/
require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
require_once dirname(__FILE__) . '/../../3rdparty/unifiprotectapi.class.php';

class unifiprotect extends eqLogic {
	/***************************Attributs*******************************/
	/** @var \unifiprotectapi */
	private static $_unifiprotectController = null;
	/** Connection settings used by the cached controller */
	private static $_unifiprotectSettings = null;
	/** Smart zone detections waiting for their detected type: event id => time first seen */
	private static $_pendingSmartEvents = array();
	/** Events already published by this daemon: event id => time published */
	private static $_publishedEvents = array();
	public static $_encryptConfigKey = array('controller_ip', 'controller_api_key');

	public static function cronDaily() {
		self::deamon_start();
		self::sync();
	}

	public static function deamon_info() {
		$return = array();
		$return['log'] = '';
		$return['state'] = 'nok';
		$cron = cron::byClassAndFunction('unifiprotect', 'pull');
		if (is_object($cron) && $cron->running()) {
			$return['state'] = 'ok';
		}
		$return['launchable'] = 'ok';
		if (trim(config::byKey('controller_ip', 'unifiprotect', '', true)) === '') {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __('L’adresse du contrôleur UniFi Protect doit être configurée', __FILE__);
		} elseif (trim(config::byKey('controller_api_key', 'unifiprotect', '', true)) === '') {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __('La clé API UniFi Protect doit être configurée', __FILE__);
		}
		return $return;
	}

	public static function deamon_start() {
		self::deamon_stop();
		$cron = cron::byClassAndFunction('unifiprotect', 'pull');
		if (!is_object($cron)) {
			$cron = new cron();
		}
		$cron->setClass('unifiprotect');
		$cron->setFunction('pull');
		$cron->setDeamon(1);
		$cron->setDeamonSleepTime(1);
		$cron->setEnable(1);
		$cron->setSchedule('* * * * *');
		$cron->setTimeout(1440);
		$cron->save();
		$cron->stop();

		$deamon_info = self::deamon_info();
		if ($deamon_info['launchable'] != 'ok') {
			throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
		}
		$cron = cron::byClassAndFunction('unifiprotect', 'pull');
		if (!is_object($cron)) {
			throw new Exception(__('Tache cron introuvable', __FILE__));
		}
		$cron->run();
	}

	public static function deamon_stop() {
		$cron = cron::byClassAndFunction('unifiprotect', 'pull');
		self::killController();
		if (is_object($cron)) {
			$cron->halt();
		}
	}

	/**
	 * @param bool $_mode
	 * @return void
	 * @throws Exception
	 */
	public static function deamon_changeAutoMode($_mode) {
		$cron = cron::byClassAndFunction('unifiprotect', 'pull');
		if (!is_object($cron)) {
			throw new Exception(__('Tache cron introuvable', __FILE__));
		}
		$cron->setEnable($_mode);
		$cron->save();
	}

	public static function devicesParameters($_device = '') {
		$return = array();
		$files = ls(__DIR__ . '/../config/devices', '*.json', false, array('files', 'quiet'));
		foreach ($files as $file) {
			try {
				$content = is_json(file_get_contents(__DIR__ . '/../config/devices/' . $file), false);
				if ($content != false) {
					$return[str_replace('.json', '', $file)] = $content;
				}
			} catch (Exception $e) {
			}
		}
		if (isset($_device) && $_device != '') {
			if (isset($return[$_device])) {
				return $return[$_device];
			}
			return array();
		}
		return $return;
	}

	public static function getController() {
		// The daemon keeps its client: drop it when the address or the API key changes.
		if (self::$_unifiprotectController !== null && self::$_unifiprotectSettings !== self::connectionSettings()) {
			log::add('unifiprotect', 'info', 'UniFi Protect connection settings changed, opening a new connection');
			self::killController();
		}
		return self::$_unifiprotectController ?? self::login();
	}

	public static function killController() {
		if (self::$_unifiprotectController !== null) {
			self::$_unifiprotectController->logout();
		}
		self::$_unifiprotectController = null;
		self::$_unifiprotectSettings = null;
	}

	private static function connectionSettings() {
		return array(
			'url' => 'https://' . config::byKey('controller_ip', 'unifiprotect', '', true) . ':' . config::byKey('controller_port', 'unifiprotect', '443', true),
			'api_key' => config::byKey('controller_api_key', 'unifiprotect', '', true),
		);
	}

	/** @return unifiprotectapi|false A client that has not called the API yet */
	private static function newClient($_settings) {
		try {
			return new unifiprotectapi($_settings['api_key'], $_settings['url']);
		} catch (Exception $e) {
			log::add('unifiprotect', 'error', $e->getMessage());
			return false;
		}
	}

	public static function login() {
		$settings = self::connectionSettings();
		$controller = self::newClient($settings);
		if ($controller === false) {
			return false;
		}
		if ($controller->login() !== true) {
			log::add('unifiprotect', 'warning', $controller->get_last_error_message());
			return false;
		}
		self::$_unifiprotectController = $controller;
		self::$_unifiprotectSettings = $settings;
		return $controller;
	}

	/**
	 * @param bool $_migrate Convert equipment created by the former plugin to the new profiles.
	 *                       Only a discovery started by the user does it: migration removes commands
	 *                       that scenarios may still use.
	 * @return bool Whether all three resources were synchronized.
	 */
	public static function sync($_migrate = false) {
		$datas = self::serverInfo();
		if (isset($datas['nvr'])) {
			self::syncDevice($datas['nvr'], 'nvr', $_migrate);
		}
		foreach ($datas['cameras'] ?? array() as $camera) {
			self::syncDevice($camera, 'camera', $_migrate);
			if (class_exists('camera')) {
				$camera_jeedom = eqLogic::byLogicalId($camera['id'], 'camera');
				$existing = is_object($camera_jeedom);
				if (!$existing) {
					$camera_jeedom = new camera();
					$camera_jeedom->setIsEnable(1);
					$camera_jeedom->setIsVisible(1);
					$camera_jeedom->setName($camera['name']);
					$camera_jeedom->setEqType_name('camera');
					$camera_jeedom->setLogicalId($camera['id']);
				}
				$camera_jeedom->setConfiguration('ip', $camera['id']);
				$camera_jeedom->setConfiguration('urlStream', 'unifiprotect::get_snapshot');
				// Model image in the Camera plugin. Keep a device chosen by the user; fix the
				// G4 Bullet value written by older versions, which matches no Camera profile.
				$device = $camera_jeedom->getConfiguration('device');
				if (isset($camera['type']) && is_string($camera['type']) && !in_array($camera['type'], array('', 'UNKNOWN'), true)
					&& ($device === '' || $device === 'ubiquiti.g4_bullet')) {
					$profile = 'ubiquiti.' . $camera['type'];
					$camera_jeedom->setConfiguration('device', $profile);
					if ($existing) {
						// Only change the image. Importing an empty Camera profile removes its commands.
						$camera_jeedom->setConfiguration('applyDevice', $profile);
					}
				}
				$camera_jeedom->save();
				// A new device makes the Camera plugin import its profile, whose urlStream replaces
				// the Protect snapshot. save(true) does not apply the profile again.
				if ($camera_jeedom->getConfiguration('urlStream') !== 'unifiprotect::get_snapshot') {
					$camera_jeedom->setConfiguration('urlStream', 'unifiprotect::get_snapshot');
					$camera_jeedom->save(true);
				}
			}
		}
		foreach ($datas['chimes'] ?? array() as $chime) {
			self::syncDevice($chime, 'chime', $_migrate);
		}
		self::updateStates($datas);
		return isset($datas['nvr'], $datas['cameras'], $datas['chimes']);
	}

	private static function syncDevice($device, $kind, $_migrate) {
		$eqLogic = self::findEquipment($device, $kind);
		if (is_object($eqLogic) && !$_migrate && !in_array($eqLogic->getConfiguration('type'), array('nvr', 'camera', 'chime'), true)) {
			log::add('unifiprotect', 'info', 'Equipment ' . $eqLogic->getHumanName() . ' not migrated yet: run the device discovery from the plugin configuration');
			return;
		}
		if (!is_object($eqLogic)) {
			$eqLogic = new unifiprotect();
			$eqLogic->setName($device['name']);
			$eqLogic->setIsEnable(1);
			$eqLogic->setIsVisible(1);
			$eqLogic->setLogicalId($kind === 'nvr' ? 'nvr::' . $device['id'] : $device['mac']);
			$eqLogic->setEqType_name('unifiprotect');
		}

		// Before Protect exposed the model, Jeedom used its name as the profile.
		$model = $device['type'] ?? '';
		if (!is_string($model) || $model === '' || $model === $kind || $model === 'UNKNOWN') {
			$model = $eqLogic->getConfiguration('model', $eqLogic->getConfiguration('type'));
		}
		if ($model !== '' && $model !== $kind) {
			$eqLogic->setConfiguration('model', $model);
		}
		$eqLogic->setConfiguration('type', $kind);
		$eqLogic->setConfiguration('isNVR', $kind === 'nvr');
		$eqLogic->setConfiguration('isCamera', $kind === 'camera');
		$eqLogic->setConfiguration('isChime', $kind === 'chime');
		$eqLogic->setConfiguration('device_id', $device['id']);
		$eqLogic->setConfiguration('model_key', $device['modelKey']);
		foreach (array('mac', 'guid') as $field) {
			if (isset($device[$field]) && is_string($device[$field])) {
				$eqLogic->setConfiguration($field, $device[$field]);
			}
		}
		if ($kind === 'nvr') {
			$eqLogic->setConfiguration('hardware', $device['version']);
		}
		$eqLogic->save();
	}

	private static function findEquipment($device, $kind) {
		if (isset($device['mac']) && $device['mac'] !== '') {
			$eqLogic = self::byLogicalId($device['mac'], 'unifiprotect');
			if (is_object($eqLogic)) {
				return $eqLogic;
			}
		}

		$eqLogics = self::byType('unifiprotect');
		foreach ($eqLogics as $eqLogic) {
			if ($eqLogic->getConfiguration('device_id') == $device['id']) {
				return $eqLogic;
			}
		}
		// Only then reuse an NVR whose id is unknown, e.g. created by an older version.
		if ($kind === 'nvr') {
			foreach ($eqLogics as $eqLogic) {
				if ($eqLogic->getConfiguration('isNVR', false)) {
					return $eqLogic;
				}
			}
		}
		return null;
	}

	private static function serverInfo() {
		$controller = self::getController();
		if (!$controller) {
			throw new Exception(__('Impossible de se connecter à l’API officielle UniFi Protect', __FILE__));
		}
		$datas = $controller->get_server_info();
		if ($datas === false) {
			// A revoked key must not stay cached in the daemon: log in again on the next attempt.
			if (in_array($controller->get_last_http_code(), array(401, 403), true)) {
				self::killController();
			}
			throw new Exception(__('Réponse invalide de l’API officielle UniFi Protect', __FILE__) . ' : ' . $controller->get_last_error_message());
		}
		// Avoid repeating the same partial failure on every poll.
		static $lastWarning = '';
		$warning = $controller->get_last_error_message();
		if ($warning !== '' && $warning !== $lastWarning) {
			log::add('unifiprotect', 'warning', $warning);
		}
		$lastWarning = $warning;
		return $datas;
	}

	// Only the long-running Jeedom daemon owns the WebSocket subscription.
	public static function pull() {
		static $nextRefresh = 0;
		if (time() >= $nextRefresh) {
			try {
				self::refreshDevices();
				$nextRefresh = time() + max(1, (int) config::byKey('DeamonSleepTime', 'unifiprotect', 3));
			} catch (Exception $e) {
				log::add('unifiprotect', 'warning', $e->getMessage());
				$nextRefresh = time() + 15;
			}
		}
		if (!is_object(self::$_unifiprotectController)) {
			return;
		}
		self::forgetOldEvents(self::$_pendingSmartEvents);
		self::forgetOldEvents(self::$_publishedEvents);
		try {
			$cameras = null;
			foreach (self::$_unifiprotectController->get_events() as $message) {
				$event = $message['item'];
				if ($cameras === null) {
					$cameras = array();
					foreach (self::byType('unifiprotect', true) as $eqLogic) {
						if ($eqLogic->getConfiguration('isCamera', false)) {
							$cameras[$eqLogic->getConfiguration('device_id')] = $eqLogic;
						}
					}
				}
				if (isset($event['device']) && is_string($event['device']) && isset($cameras[$event['device']])) {
					// A failing command update must not stop the daemon nor drop the subscription.
					try {
						$cameras[$event['device']]->updateEvent($message['type'], $event);
					} catch (Throwable $e) {
						log::add('unifiprotect', 'error', 'Event update failed for ' . $cameras[$event['device']]->getHumanName() . ': ' . $e->getMessage());
					}
				}
			}
		} catch (RuntimeException $e) {
			log::add('unifiprotect', 'warning', $e->getMessage());
		}
	}

	/** Keep the event ids of the last 30 minutes only */
	private static function forgetOldEvents(array &$_events) {
		foreach ($_events as $id => $seen) {
			if (time() - $seen > 1800) {
				unset($_events[$id]);
			}
		}
	}

	/**
	 * Publish each event once. Updates are only used to complete a smart zone detection
	 * received without its detected type, so the end of an event never triggers scenarios again.
	 *
	 * @param string $_action add or update
	 * @param array $_event
	 */
	private function updateEvent($_action, $_event) {
		if (!isset($_event['id'], $_event['start'], $_event['type']) || !is_string($_event['id']) || $_event['id'] === ''
			|| !is_numeric($_event['start']) || $_event['start'] <= 0 || !is_string($_event['type']) || $_event['type'] === '') {
			return;
		}
		$id = $_event['id'];
		if (isset(self::$_publishedEvents[$id]) || $this->getCache('event::lastId') === $id) {
			return;
		}
		if ($_action !== 'add' && !isset(self::$_pendingSmartEvents[$id])) {
			return;
		}
		$type = $_event['type'];
		if ($type === 'smartDetectZone') {
			$smartTypes = $_event['smartDetectTypes'] ?? null;
			if (is_array($smartTypes) && isset($smartTypes[0]) && is_string($smartTypes[0]) && $smartTypes[0] !== '') {
				$type = $smartTypes[0];
			} elseif (empty($_event['end'])) {
				// Protect may send the detected type only in a later update of the same event.
				self::$_pendingSmartEvents[$id] ??= time();
				return;
			}
			// Otherwise the event ended without a type: publish smartDetectZone rather than nothing.
		}
		unset(self::$_pendingSmartEvents[$id]);
		$start = (float) $_event['start'];
		$date = date('Y-m-d H:i:s', (int) ($start / 1000));
		// A late ring can still be the latest ring even after a more recent motion.
		if ($type === 'motion' || $type === 'ring') {
			$command = $type === 'motion' ? 'lastMotion' : 'lastRing';
			$key = 'event::' . $command . 'Start';
			if ($start > $this->getCache($key, 0)) {
				$this->checkAndUpdateCmd($command, $date);
				$this->setCache($key, $start);
			}
		}
		// Keep the event and its date together, including when a smart detection completes late.
		if ($start >= $this->getCache('event::lastStart', 0)) {
			$this->checkAndUpdateCmd('event::lastDate', $date);
			$this->checkAndUpdateCmd('event::last', $type);
			$this->setCache(array('event::lastId' => $id, 'event::lastStart' => $start));
		} else {
			log::add('unifiprotect', 'debug', $this->getHumanName() . ' : événement ' . $type . ' (' . $id . ') du ' . $date
				. ' non publié dans event::last, plus ancien que le dernier événement publié ('
				. date('Y-m-d H:i:s', (int) ($this->getCache('event::lastStart', 0) / 1000)) . ')');
		}
		self::$_publishedEvents[$id] = time();
	}

	public static function refreshDevices() {
		try {
			$datas = self::serverInfo();
		} catch (Exception $e) {
			foreach (self::byType('unifiprotect', true) as $eqLogic) {
				$eqLogic->checkAndUpdateCmd('state', $eqLogic->getConfiguration('isNVR', false) ? 0 : 'DISCONNECTED');
				$eqLogic->checkAndUpdateCmd('isConnected', 0);
			}
			throw $e;
		}
		self::updateStates($datas);
	}

	private static function updateStates($datas) {
		$devices = array();
		foreach (array('cameras', 'chimes') as $resource) {
			if (isset($datas[$resource])) {
				$devices[$resource] = array_column($datas[$resource], null, 'id');
			}
		}
		foreach (self::byType('unifiprotect', true) as $eqLogic) {
			if ($eqLogic->getConfiguration('isNVR', false)) {
				if (isset($datas['nvr'])) {
					$eqLogic->update_cmds($datas['nvr']);
				}
				continue;
			}
			$resource = $eqLogic->getConfiguration('isChime', false) ? 'chimes' : 'cameras';
			if (isset($devices[$resource])) {
				$id = $eqLogic->getConfiguration('device_id');
				$eqLogic->update_cmds($devices[$resource][$id] ?? array('state' => 'DISCONNECTED', 'isConnected' => false));
			}
		}
	}

	public function update_cmds($datas) {
		foreach ($this->getCmd('info') as $cmd) {
			$paths = explode('::', $cmd->getLogicalId());
			$value = $datas;
			foreach ($paths as $key) {
				if (!is_array($value) || !array_key_exists($key, $value)) {
					continue 2;
				}
				$value = $value[$key];
			}
			$this->checkAndUpdateCmd($cmd, $value);
		}
	}

	public static function get_snapshot(\eqLogic $_eqLogic) {
		// Outside the daemon, skip /meta/info: the snapshot request checks the API key itself.
		$controller = self::$_unifiprotectController !== null ? self::getController() : self::newClient(self::connectionSettings());
		if (!is_object($controller)) {
			return null;
		}
		$camera_id = $_eqLogic->getEqType_name() == 'camera'
			? $_eqLogic->getConfiguration('ip')
			: $_eqLogic->getConfiguration('device_id');
		$snapshot = $controller->get_snapshot($camera_id);
		if ($snapshot === false) {
			log::add('unifiprotect', 'error', 'Erreur de récupération du snapshot : ' . $controller->get_last_error_message());
			return null;
		}
		return $snapshot;
	}


	/***********************Methode d'instance**************************/

	public function postSave() {
		$this->applyModuleConfiguration();
	}

	public function applyModuleConfiguration() {
		$type = $this->getConfiguration('type');
		if (!in_array($type, array('nvr', 'camera', 'chime'), true) || $this->getConfiguration('applyType') === $type) {
			return true;
		}

		// A full replacement also deletes custom commands. Retire only former plugin fields.
		$obsolete = array(
			'lastSeen', 'isRecording', 'event::lastScore', 'recordingSettings::mode', 'setRecordingMode', 'setNotification',
			'nvr::uptime', 'nvr::lastSeen', 'nvr::isSshEnabled', 'nvr::errorCode', 'memory_used', 'tmpfs_used',
			'nvr::systemInfo::cpu::averageLoad', 'nvr::systemInfo::cpu::temperature', 'nvr::storageStats::utilization'
		);
		foreach ($this->getCmd() as $cmd) {
			if (in_array($cmd->getLogicalId(), $obsolete, true)) {
				$cmd->remove();
			}
		}
		$this->setConfiguration('applyType', $type);
		$this->save(true);
		$this->importConfig();
	}

	public function importConfig(bool $_dontRemove = true) {
		if ($this->getConfiguration('type') == '') {
			return true;
		}
		$device = self::devicesParameters($this->getConfiguration('type'));
		if (!is_array($device) || !isset($device['commands'])) {
			return true;
		}
		log::add(__CLASS__, 'info', "Apply configuration for device type " . $this->getConfiguration('type'));
		$isDoorbell = stripos($this->getConfiguration('model'), 'doorbell') !== false;
		foreach ($device['commands'] as $index => $command) {
			if ($_dontRemove && is_object($this->getCmd(null, $command['logicalId']))) {
				unset($device['commands'][$index]);
			} elseif ($command['logicalId'] === 'lastRing' && $isDoorbell) {
				$device['commands'][$index]['isVisible'] = '1';
			}
		}
		$this->import($device, $_dontRemove);
	}

	public function getImage() {
		if (method_exists($this, 'getCustomImage')) {
			$customImage = $this->getCustomImage();
			if ($customImage !== null) {
				return $customImage;
			}
		}
		$model = $this->getConfiguration('model', $this->getConfiguration('type'));
		if (preg_match('/^[a-zA-Z0-9 ._-]+$/D', $model) && is_file(__DIR__ . '/../config/devices/' . $model . '.png')) {
			return 'plugins/unifiprotect/core/config/devices/' . $model . '.png';
		}
		return false;
	}
}

class unifiprotectCmd extends cmd {
	/***************************Attributs*******************************/

	/*************************Methode static****************************/

	/***********************Methode d'instance**************************/


	public function execute($_options = null) {
		if ($this->getType() == 'info') {
			return;
		}
		if ($this->getLogicalId() !== 'refresh') {
			throw new Exception(__('Commande indisponible avec l’API officielle UniFi Protect', __FILE__));
		}
		unifiprotect::refreshDevices();
	}

	/************************Getteur Setteur****************************/
}

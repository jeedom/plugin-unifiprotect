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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function unifiprotect_install() {
    $cron = cron::byClassAndFunction('unifiprotect', 'pull');
    if (!is_object($cron)) {
        $cron = new cron();
        $cron->setClass('unifiprotect');
        $cron->setFunction('pull');
        $cron->setDeamon(1);
        $cron->setDeamonSleepTime(1);
        $cron->setEnable(1);
        $cron->setSchedule('* * * * *');
        $cron->setTimeout(1440);
        $cron->save();
    }
}

function unifiprotect_update() {
    // Existing hardware profiles are migrated only after a successful discovery.
    $cron = cron::byClassAndFunction('unifiprotect', 'pull');
    if (is_object($cron)) {
        $cron->setDeamonSleepTime(1);
        $cron->save();
    }
    foreach (eqLogic::byType('unifiprotect') as $eqLogic) {
        if ($eqLogic->getConfiguration('type') === 'camera' && !is_object($eqLogic->getCmd('info', 'event::last'))) {
            $eqLogic->importConfig();
        }
    }

    config::remove('controller_user', 'unifiprotect');
    config::remove('controller_password', 'unifiprotect');
    config::remove('site_id', 'unifiprotect');
    // Live events come from the official subscription and can no longer be disabled.
    config::remove('dontGetEvent', 'unifiprotect');
}

function unifiprotect_remove() {
    $cron = cron::byClassAndFunction('unifiprotect', 'pull');
    if (is_object($cron)) {
        $cron->remove();
    }
}

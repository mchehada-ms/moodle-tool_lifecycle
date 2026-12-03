<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Step subplugin which holds a course for a waiting period before it proceeds to the next step.
 *
 * @package    lifecyclestep_wait
 * @copyright  2026 Mahmoud Chehada, ssystems GmbH <mchehada@ssystems.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_lifecycle\step;

use tool_lifecycle\local\manager\process_data_manager;
use tool_lifecycle\local\manager\process_manager;
use tool_lifecycle\local\manager\settings_manager;
use tool_lifecycle\local\response\step_response;
use tool_lifecycle\settings_type;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');

/**
 * Step subplugin which holds a course for a waiting period before it proceeds to the next step.
 *
 * Like the email step, the step uses the waiting mechanism of the processor. The point in time until which
 * a course waits is calculated once, when the course enters the step, and is stored per process.
 * Changing the step settings later on therefore only affects courses which enter the step afterwards.
 *
 * @package    lifecyclestep_wait
 * @copyright  2026 Mahmoud Chehada, ssystems GmbH <mchehada@ssystems.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class wait extends libbase {
    /** @var string Process data key storing the timestamp until which a course waits. */
    public const PROCDATA_WAITUNTIL = 'waituntil';

    /** @var int Default waiting period (one week). */
    public const DEFAULT_DURATION = WEEKSECS;

    /**
     * Calculates the end of the waiting period, stores it for the process and holds the course.
     *
     * @param int $processid of the respective process.
     * @param int $instanceid of the step instance.
     * @param \stdClass $course to be processed.
     * @return step_response
     */
    public function process_course($processid, $instanceid, $course) {
        $waituntil = $this->calculate_wait_until($instanceid, time());
        process_data_manager::set_process_data($processid, $instanceid, self::PROCDATA_WAITUNTIL, $waituntil);
        return $this->get_response($waituntil);
    }

    /**
     * Proceeds when the stored end of the waiting period is reached.
     *
     * @param int $processid of the respective process.
     * @param int $instanceid of the step instance.
     * @param \stdClass $course to be processed.
     * @return step_response
     */
    public function process_waiting_course($processid, $instanceid, $course) {
        $waituntil = process_data_manager::get_process_data($processid, $instanceid, self::PROCDATA_WAITUNTIL);
        if ($waituntil === null || $waituntil === '') {
            // No end stored (should not happen): calculate it from the time the course entered the step.
            $process = process_manager::get_process_by_id($processid);
            $waituntil = $this->calculate_wait_until($instanceid, $process ? (int) $process->timestepchanged : time());
            process_data_manager::set_process_data($processid, $instanceid, self::PROCDATA_WAITUNTIL, $waituntil);
        }
        return $this->get_response((int) $waituntil);
    }

    /**
     * The return value should be equivalent with the name of the subplugin folder.
     *
     * @return string technical name of the subplugin
     */
    public function get_subpluginname() {
        return 'wait';
    }

    /**
     * Defines which settings each instance of the subplugin offers for the user to define.
     *
     * The waiting period is editable on active workflows, since the end of the waiting period of a waiting course
     * is stored when it enters the step and is not affected by later changes.
     *
     * @return instance_setting[] containing settings keys and PARAM_TYPES
     */
    public function instance_settings() {
        return [
            new instance_setting('status', PARAM_INT, true),
            new instance_setting('duration', PARAM_INT, true),
        ];
    }

    /**
     * Adds the settings of the step to the step instance form.
     *
     * @param \MoodleQuickForm $mform
     */
    public function extend_add_instance_form_definition($mform) {
        $elementname = 'status';
        $options = [
            self::STEPACTIVE => get_string('active', 'tool_lifecycle'),
            self::STEPSTOPPED => get_string('stopped', 'tool_lifecycle'),
        ];
        $mform->addElement('select', $elementname, get_string('status', 'tool_lifecycle'), $options);
        $mform->addHelpButton($elementname, 'stopped', 'tool_lifecycle');
        $mform->setType($elementname, PARAM_INT);
        $mform->setDefault($elementname, self::STEPACTIVE);

        $elementname = 'duration';
        $mform->addElement('duration', $elementname, get_string('duration', 'lifecyclestep_wait'));
        $mform->addHelpButton($elementname, 'duration', 'lifecyclestep_wait');
        $mform->setType($elementname, PARAM_INT);
        $mform->setDefault($elementname, self::DEFAULT_DURATION);
    }

    /**
     * Validates the step settings.
     *
     * @param array $error Array containing all errors.
     * @param array $data Data passed from the moodle form to be validated
     */
    public function extend_add_instance_form_validation(&$error, $data) {
        if ((int) ($data['duration'] ?? 0) <= 0) {
            $error['duration'] = get_string('error_duration', 'lifecyclestep_wait');
        }
    }

    /**
     * Ensure the validity of settings upon backup restoration.
     *
     * @param array $settings
     * @return array List of errors with settings. If empty, the given settings are valid.
     */
    public function ensure_validity(array $settings): array {
        if ((int) ($settings['duration'] ?? 0) <= 0) {
            return [get_string('error_duration', 'lifecyclestep_wait')];
        }
        return [];
    }

    /**
     * Returns the string of the specific icon for this step.
     *
     * @return string icon string
     */
    public function get_icon() {
        return 'i/scheduled';
    }

    /**
     * Returns if this step type is stoppable.
     *
     * @return bool
     */
    public function is_stoppable() {
        return true;
    }

    /**
     * Calculates the end of the waiting period of a course which entered the step at the given time.
     *
     * @param int $instanceid of the step instance.
     * @param int $entered timestamp at which the course entered the step.
     * @return int timestamp
     */
    private function calculate_wait_until($instanceid, int $entered): int {
        $settings = settings_manager::get_settings($instanceid, settings_type::STEP) ?: [];
        return $entered + max(0, (int) ($settings['duration'] ?? self::DEFAULT_DURATION));
    }

    /**
     * Returns proceed if the end of the waiting period is reached, waiting otherwise.
     *
     * @param int $waituntil end of the waiting period.
     * @return step_response
     */
    private function get_response(int $waituntil) {
        return $waituntil <= time() ? step_response::proceed() : step_response::waiting();
    }
}

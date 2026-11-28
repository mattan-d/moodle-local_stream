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
 * Put every recording back on the upload queue and run the upload task.
 *
 * @package    local_stream
 * @copyright  2026 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/local/stream/locallib.php');

list($options, $unrecognized) = cli_get_params(
        [
                'help' => false,
                'dry-run' => false,
                'queue-only' => false,
                'include-deleted' => false,
                'skip-ready' => false,
        ],
        [
                'h' => 'help',
                'n' => 'dry-run',
        ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    $help = "Force the Stream upload task for recordings already stored in Moodle.

Recordings are set back to the upload queue (status 0, tries 0) and the upload
task then runs in this process. Deleted recordings stay out unless
--include-deleted is set. Ready recordings are included unless --skip-ready is set.

Options:
-n, --dry-run         Show how many recordings would be queued, then stop
--queue-only          Queue the recordings and leave the upload to cron
--include-deleted     Also queue recordings marked deleted
--skip-ready          Leave recordings that are already ready
-h, --help            Print out this help

Examples:
\$ php local/stream/cli/force_upload.php --dry-run
\$ php local/stream/cli/force_upload.php
\$ php local/stream/cli/force_upload.php --queue-only --skip-ready
";
    echo $help;
    exit(0);
}

global $DB;

@set_time_limit(0);
raise_memory_limit(MEMORY_HUGE);

$select = '1=1';
$params = [];
if (empty($options['include-deleted'])) {
    $select .= ' AND status <> :deleted';
    $params['deleted'] = local_stream_help::MEETING_STATUS_DELETED;
}
if (!empty($options['skip-ready'])) {
    $select .= ' AND status <> :ready';
    $params['ready'] = local_stream_help::MEETING_STATUS_READY;
}

$count = $DB->count_records_select('local_stream_rec', $select, $params);
cli_writeln('Recordings to queue: ' . $count);

if (!empty($options['dry-run'])) {
    exit(0);
}

if ($count > 0) {
    $updateparams = $params;
    $updateparams['newstatus'] = local_stream_help::MEETING_STATUS_QUEUE;
    $DB->execute(
            "UPDATE {local_stream_rec}
                SET status = :newstatus, tries = 0
              WHERE $select",
            $updateparams
    );
    cli_writeln('Queued ' . $count . ' recording(s) for upload.');
}

if (!empty($options['queue-only'])) {
    cli_writeln('Upload task was not started. Cron will upload the queue.');
    exit(0);
}

cli_writeln('Running the upload task...');
$task = new \local_stream\task\upload();
$task->execute();
cli_writeln('Upload task finished.');

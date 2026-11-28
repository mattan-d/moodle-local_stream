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
 * Upload recordings whose status is failed or queued.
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
    $help = "Upload recordings whose status is failed or queued.

Failed recordings are put back on the upload queue (status 0, tries 0).
Queued recordings are included as they are. The upload task then runs
for those recordings only.

Options:
-n, --dry-run     Show how many recordings would be uploaded, then stop
--queue-only      Reset the failed recordings and leave the upload to cron
-h, --help        Print out this help

Examples:
\$ php local/stream/cli/force_upload.php --dry-run
\$ php local/stream/cli/force_upload.php
\$ php local/stream/cli/force_upload.php --queue-only
";
    echo $help;
    exit(0);
}

global $DB;

@set_time_limit(0);
raise_memory_limit(MEMORY_HUGE);

$select = 'status = :failed OR status = :queued';
$params = [
        'failed' => local_stream_help::MEETING_STATUS_INVALID,
        'queued' => local_stream_help::MEETING_STATUS_QUEUE,
];
$ids = $DB->get_fieldset_select('local_stream_rec', 'id', $select, $params);
$count = count($ids);
$failedcount = $DB->count_records('local_stream_rec', ['status' => local_stream_help::MEETING_STATUS_INVALID]);
$queuedcount = $DB->count_records('local_stream_rec', ['status' => local_stream_help::MEETING_STATUS_QUEUE]);
cli_writeln('Recordings to upload: ' . $count . ' (failed ' . $failedcount . ', queued ' . $queuedcount . ')');

if (!empty($options['dry-run']) || $count < 1) {
    exit(0);
}

foreach (array_chunk($ids, 500) as $chunk) {
    list($insql, $inparams) = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
    $inparams['newstatus'] = local_stream_help::MEETING_STATUS_QUEUE;
    $DB->execute(
            "UPDATE {local_stream_rec}
                SET status = :newstatus, tries = 0
              WHERE id $insql",
            $inparams
    );
}
cli_writeln('Prepared ' . $count . ' recording(s) for upload.');

if (!empty($options['queue-only'])) {
    cli_writeln('Upload task was not started. Cron will upload the queue.');
    exit(0);
}

cli_writeln('Running the upload task for the failed and queued recordings...');
$task = new \local_stream\task\upload();
$task->recordingids = array_map('intval', $ids);
$task->execute();
cli_writeln('Upload task finished.');

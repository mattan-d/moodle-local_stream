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
 * Action log for one recording.
 *
 * @package    local_stream
 * @copyright  2026 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

require_login();

$id = required_param('id', PARAM_INT);

$context = context_system::instance();
require_capability('local/stream:manage', $context);

$recording = $DB->get_record('local_stream_rec', ['id' => $id], '*', MUST_EXIST);

$baseurl = new moodle_url('/local/stream/logs.php', ['id' => $id]);
$title = get_string('recordinglogs', 'local_stream');
$PAGE->set_context($context);
$PAGE->set_url($baseurl);
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->set_pagelayout('admin');

$logstable = $DB->get_manager()->table_exists('local_stream_action_log');
$logs = $logstable
        ? $DB->get_records('local_stream_action_log', ['recid' => $id], 'timecreated DESC, id DESC')
        : [];

$help = new local_stream_help();
$downloadurl = new moodle_url('/local/stream/index.php', ['action' => 'download', 'id' => $id]);

echo $OUTPUT->header();
echo $OUTPUT->heading($title . ': ' . format_string($recording->topic));
echo html_writer::div(
        html_writer::link(new moodle_url('/local/stream/index.php'), get_string('browselist', 'local_stream'))
        . ' | '
        . html_writer::link($downloadurl, get_string('directdownload', 'local_stream'))
);
$directfile = $help->recording_direct_file_url($recording);
if ($directfile !== '') {
    echo html_writer::div(html_writer::link($directfile, $directfile, ['target' => '_blank', 'rel' => 'noreferrer']));
}

if (!$logstable) {
    echo $OUTPUT->notification(get_string('logstablenotready', 'local_stream'), \core\output\notification::NOTIFY_ERROR);
    echo $OUTPUT->footer();
    exit;
}

if (!$logs) {
    echo $OUTPUT->notification(get_string('nologs', 'local_stream'), \core\output\notification::NOTIFY_INFO);
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->head = [
        get_string('logtime', 'local_stream'),
        get_string('loguser', 'local_stream'),
        get_string('logaction', 'local_stream'),
        get_string('status'),
        get_string('logmessage', 'local_stream'),
        get_string('logdetail', 'local_stream'),
];
$table->attributes['class'] = 'generaltable';

foreach ($logs as $log) {
    $userlabel = '';
    if (!empty($log->userid)) {
        $user = $DB->get_record('user', ['id' => $log->userid]);
        if ($user) {
            $userlabel = html_writer::link(new moodle_url('/user/profile.php', ['id' => $user->id]), fullname($user));
        }
    }
    if ($log->action === 'recover') {
        $action = get_string('actionrecover', 'local_stream');
    } else if ($log->action === 'download') {
        $action = get_string('actiondownload', 'local_stream');
    } else {
        $action = s($log->action);
    }
    $status = !empty($log->success)
            ? get_string('logsuccess', 'local_stream')
            : get_string('logfailed', 'local_stream');
    $detail = $log->detail === null || $log->detail === ''
            ? ''
            : html_writer::tag('pre', local_stream_log_detail_html($log->detail), ['style' => 'white-space: pre-wrap; margin: 0;']);
    $table->data[] = [
            userdate((int) $log->timecreated),
            $userlabel,
            $action,
            $status,
            s($log->message),
            $detail,
    ];
}

echo html_writer::table($table);
echo $OUTPUT->footer();

/**
 * Escape log text and turn URLs into links.
 *
 * @param string $detail
 * @return string
 */
function local_stream_log_detail_html(string $detail): string {
    $parts = preg_split('#(https?://\S+)#', $detail, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return s($detail);
    }
    $html = '';
    foreach ($parts as $part) {
        if (preg_match('#^https?://#', $part)) {
            $url = rtrim($part, '.,);');
            $html .= html_writer::link($url, $url, ['target' => '_blank', 'rel' => 'noreferrer']);
            $html .= s(substr($part, strlen($url)));
        } else {
            $html .= s($part);
        }
    }
    return $html;
}

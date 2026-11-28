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
 * Server-to-server API: course recordings for a Moodle user (by email).
 *
 * Used by the Stream mobile videos endpoint so the app can show the same
 * course-linked recordings as לוח ההקלטות (local_stream index).
 *
 * Auth: Authorization: Bearer <local_stream/streamkey>
 * Query/body: email (required), limit (optional, default 50), course (optional)
 *
 * @package    local_stream
 * @copyright  2026 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/locallib.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($auth === '' && function_exists('getallheaders')) {
    $headers = getallheaders();
    if (is_array($headers)) {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $auth = (string) $value;
                break;
            }
        }
    }
}
$token = '';
if (preg_match('/Bearer\s+(\S+)/i', $auth, $match)) {
    $token = $match[1];
}
$expected = (string) get_config('local_stream', 'streamkey');
if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'unauthorized', 'recordings' => []]);
    exit;
}

$email = optional_param('email', '', PARAM_RAW_TRIMMED);
if ($email === '' && !empty($_POST['email'])) {
    $email = trim((string) $_POST['email']);
}
$email = strtolower($email);
$limit = optional_param('limit', 50, PARAM_INT);
$limit = max(1, min(100, $limit));
$course = optional_param('course', 0, PARAM_INT);

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'missing_email', 'recordings' => []]);
    exit;
}

$user = $DB->get_record_select(
    'user',
    'LOWER(email) = :email AND deleted = 0 AND suspended = 0',
    ['email' => $email],
    '*',
    IGNORE_MULTIPLE
);
if (!$user) {
    echo json_encode(['success' => true, 'recordings' => [], 'total' => 0]);
    exit;
}

\core\session\manager::set_user($user);

if (!empty($CFG->streamdisablefromstudents)) {
    $gate = new local_stream_help();
    if (!$gate->has_capability_to_edit()) {
        echo json_encode(['success' => true, 'recordings' => [], 'total' => 0, 'blocked' => true]);
        exit;
    }
}

$help = new local_stream_help();
$params = [
    'status' => [local_stream_help::MEETING_STATUS_READY],
    'recstatus' => -1,
];
if ($course > 1) {
    $params['course'] = $course;
}

$meetings = $help->get_meetings($params, false, 0, $limit);
if (!is_array($meetings)) {
    $meetings = [];
}

$recordings = [];
foreach ($meetings as $row) {
    $streamid = (int) ($row->streamid ?? 0);
    if ($streamid < 1) {
        continue;
    }

    $courseid = (int) ($row->course ?? 0);
    $coursename = '';
    if ($courseid > 1) {
        $courserec = $DB->get_record('course', ['id' => $courseid], 'id, fullname');
        if ($courserec) {
            $coursename = format_string(
                $courserec->fullname,
                true,
                ['context' => context_course::instance($courseid)]
            );
        }
    }

    $locked = false;
    if (method_exists($help, 'recording_locked_for_student')) {
        $locked = (bool) $help->recording_locked_for_student($row);
    }
    if ($locked) {
        continue;
    }

    $recordings[] = [
        'stream_id' => $streamid,
        'recording_id' => (int) ($row->id ?? 0),
        'topic' => (string) ($row->topic ?? ''),
        'course_id' => $courseid,
        'course_name' => $coursename,
        'start_time' => (string) ($row->starttime ?? ''),
        'duration' => (string) ($row->duration ?? ''),
        'email' => (string) ($row->email ?? ''),
    ];
}

echo json_encode([
    'success' => true,
    'email' => $email,
    'total' => count($recordings),
    'recordings' => $recordings,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;

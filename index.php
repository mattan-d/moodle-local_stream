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
 *  Dashboard page
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');
if (is_readable($CFG->dirroot . '/mod/stream/locallib.php')) {
    require_once($CFG->dirroot . '/mod/stream/locallib.php');
}

require_login();

if (!empty($CFG->streamdisablefromstudents)) {
    $context = context_system::instance();
    $help = new local_stream_help();

    if (!$help->has_capability_to_edit()) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('studentaccessdisabled', 'local_stream'));
    }
}

$page = optional_param('page', 0, PARAM_INT);
$courseid = optional_param('course', null, PARAM_INT);
$action = optional_param('action', null, PARAM_TEXT);
$redirect = optional_param('redirect', null, PARAM_TEXT);

$context = context_system::instance();
$PAGE->set_context($context);

require_capability('local/stream:manage', $context);

$help = new local_stream_help();
$issiteadmin = is_siteadmin();
$allowedperpage = [50, 100, 200, 500, 750];
$perpage = (int) $help->config->recordingsperpage;
if ($issiteadmin) {
    $requestedperpage = optional_param('perpage', 0, PARAM_INT);
    if (in_array($requestedperpage, $allowedperpage, true)) {
        $perpage = $requestedperpage;
        set_user_preference('local_stream_recordingsperpage', $perpage);
    } else {
        $savedperpage = (int) get_user_preferences('local_stream_recordingsperpage', 0);
        if (in_array($savedperpage, $allowedperpage, true)) {
            $perpage = $savedperpage;
        } else if (!in_array($perpage, $allowedperpage, true)) {
            $perpage = 50;
        }
    }
}

$cache = cache::make('local_stream', 'meetings_filtering');

if ($action == 'sso') {
    $help->stream_login($redirect);
}

$urlparams = [];
if ($courseid) {
    $course = $DB->get_record('course', ['id' => $courseid]);
    if ($course) {
        $context = context_course::instance($course->id);
        $PAGE->set_course($course);
        $PAGE->set_context($context);
        $urlparams['course'] = $course->id;
    }
}
if ($issiteadmin) {
    $urlparams['perpage'] = $perpage;
}
$baseurl = new moodle_url('/local/stream/index.php', $urlparams);

$strtitle = get_string('browselist', 'local_stream');
$PAGE->set_url($baseurl);
$PAGE->set_title($strtitle);
$PAGE->set_heading($strtitle);
$PAGE->set_pagelayout('admin');
$PAGE->requires->js_call_amd('local_stream/init');

$help->hooks($baseurl);

$fs = get_file_storage();
$form = new local_stream_form();

$basefilter = [];
$allstatuses = $help->all_recording_statuses();
$basefilter['status'] = $allstatuses;
$basefilter['recstatus'] = -1;

$meetingsfiltering = $cache->get('filters');
if (!$meetingsfiltering) {
    $meetingsfiltering = $basefilter;
    $meetingsfiltering['recstatus'] = -1;
    $cache->set('filters', $meetingsfiltering);
}

// Older caches stored only "ready". Treat that implicit default as "all statuses".
if (!array_key_exists('recstatus', $meetingsfiltering)) {
    $meetingsfiltering['recstatus'] = -1;
    $meetingsfiltering['status'] = $allstatuses;
    $cache->set('filters', $meetingsfiltering);
} else if ((int) $meetingsfiltering['recstatus'] < 0) {
    $meetingsfiltering['status'] = $allstatuses;
} else {
    $meetingsfiltering['status'] = [(int) $meetingsfiltering['recstatus']];
}

if ($form->is_cancelled()) {
    $reset = $basefilter;
    $reset['recstatus'] = -1;
    $cache->set('filters', $reset);
    $baseurl = new moodle_url('/local/stream/index.php');
    redirect($baseurl);
}

if ($courseid) {
    $basefilter['course'] = $courseid;
    $meetingsfiltering['course'] = $courseid;
    $cache->set('filters', $meetingsfiltering);
}

if (($search = $form->get_data()) && confirm_sesskey()) {

    if ($search->starttime > 0) {
        $meetingsfiltering['starttime'] = userdate($search->starttime, '%Y-%m-%dT%H:%M:00Z', null, false);
    }

    if ($search->endtime > 0) {
        $meetingsfiltering['endtime'] = userdate($search->endtime, '%Y-%m-%dT%H:%M:00Z', null, false);
    }

    if ($search->meeting > 0) {
        $meetingsfiltering['meetingid'] = '%' . $search->meeting . '%';
    }

    if (isset($search->email) && $search->email) {
        $meetingsfiltering['email'] = $search->email;
    }

    if (isset($search->topic) && $search->topic) {
        $meetingsfiltering['topic'] = '%' . $search->topic . '%';
    }

    if (isset($search->course) && $search->course) {
        $meetingsfiltering['course'] = $search->course;
    }

    if (isset($search->visible) && $search->visible) {
        $meetingsfiltering['visible'] = $search->visible;
    }

    if (isset($search->duration) && $search->duration) {
        $interval = new DateInterval('PT' . $search->duration . 'S');
        $meetingsfiltering['duration'] = $interval->format('%H:%I:%S');
    }

    if (isset($search->recstatus)) {
        $meetingsfiltering['recstatus'] = (int) $search->recstatus;
        if ($meetingsfiltering['recstatus'] < 0) {
            $meetingsfiltering['status'] = $allstatuses;
        } else {
            $meetingsfiltering['status'] = [$meetingsfiltering['recstatus']];
        }
    }

    $cache->set('filters', $meetingsfiltering);
}

if (!$issiteadmin) {
    $data = $help->get_meetings($basefilter, false, $page, $perpage);
    $recordingscount = $help->get_meetings($basefilter, true);
} else {
    $data = $help->get_meetings($meetingsfiltering, false, $page, $perpage);
    $recordingscount = $help->get_meetings($basefilter, true);
}

$data = json_decode(json_encode($data), true);;

if ($meetingsfiltering || isset($courseid)) {
    if ($meetingsfiltering != $basefilter) {
        $searchcount = $help->get_meetings($meetingsfiltering, true);
    }
}

// Create an HTML table with the sample data for the current page.
$table = new html_table();
$selectall = '';
if ($issiteadmin) {
    $selectall = html_writer::checkbox('selectall', 1, false, '', [
            'id' => 'local-stream-select-all',
            'aria-label' => get_string('selectall'),
    ]);
}
if ($help->has_capability_to_edit()) {
    $table->head =
            ['#', get_string('status'), get_string('course', 'local_stream'),
                    get_string('meeting', 'local_stream'),
                    get_string('starttime', 'local_stream'),
                    get_string('topic', 'local_stream'),
                    get_string('user'),
                    get_string('duration', 'local_stream'),
                    get_string('file_size', 'local_stream'),
                    get_string('participants', 'local_stream'),
                    get_string('views', 'local_stream'),
                    get_string('visible'),
                    get_string('options'),
            ];
} else {
    $table->head =
            ['#', get_string('status'), get_string('course', 'local_stream'),
                    get_string('meeting', 'local_stream'),
                    get_string('starttime', 'local_stream'),
                    get_string('topic', 'local_stream'),
                    get_string('duration', 'local_stream'),
                    get_string('options'),
            ];
}
if ($issiteadmin) {
    array_unshift($table->head, $selectall);
}

foreach ($data as $row) {

    $icons = [
            'progressbar' => new pix_icon('i/progressbar', get_string('progress', 'local_stream')),
            'preview' => new pix_icon('t/preview', get_string('preview'), 'moodle', ['class' => 'mr-2']),
            'hide' => new pix_icon('t/hide', get_string('hide'), 'moodle', ['class' => 'mr-2']),
            'show' => new pix_icon('t/show', get_string('show'), 'moodle', ['class' => 'mr-2']),
            'course' => new pix_icon('i/course', get_string('embedincourse', 'local_stream'), 'moodle', ['class' => 'mr-2']),
            'delete' => new pix_icon('t/delete', get_string('delete'), 'moodle', ['class' => 'mr-2']),
            'restore' => new pix_icon('t/restore', get_string('restore'), 'moodle', ['class' => 'mr-2']),
            'logs' => new pix_icon('i/report', get_string('viewlogs', 'local_stream'), 'moodle', ['class' => 'mr-2']),
            'download' => new pix_icon('t/download', get_string('download'), 'moodle', ['class' => 'mr-2']),
            'warning' => new pix_icon('i/warning', get_string('warning')),
            'invalid' => new pix_icon('i/invalid', get_string('invalid', 'local_stream')),
            'valid' => new pix_icon('i/valid', get_string('valid', 'local_stream')),
            'risk_dataloss' => new pix_icon('i/risk_dataloss', get_string('delete')),
    ];

    $file = new stdClass();
    $file->id = $row['id'];

    $recordingurl = $help->get_meeting($file);
    $recordingdata = json_decode($row['recordingdata']);
    $meetingdata = json_decode($row['meetingdata']);

    $locked = $help->recording_locked_for_student($row);
    $buttons = '';
    $menuitemclass = 'dropdown-item align-items-center d-flex flex-row-reverse justify-content-end';

    $payload = [
            'identifier' => $row['streamid'],
            'fullname' => fullname($USER),
            'email' => $USER->email,
    ];

    $jwt = '';
    if (is_readable($CFG->dirroot . '/mod/stream/classes/local/jwt_helper.php')) {
        require_once($CFG->dirroot . '/mod/stream/lib.php');
        // Older mod_stream releases have the JWT helper but not this function.
        if (function_exists('stream_get_connection_config')) {
            $streamconn = stream_get_connection_config();
            $accountid = trim((string) ($streamconn->accountid ?? ''));
        } else {
            $accountid = trim((string) get_config('local_stream', 'streamkey'));
            if ($accountid === '') {
                $accountid = trim((string) get_config('stream', 'accountid'));
            }
        }
        if ($accountid !== '') {
            $jwt = \mod_stream\local\jwt_helper::encode($accountid, $payload);
        }
    }
    if ($recordingurl && !$locked) {
        $icon = $icons['preview'];
        // Webex without sync has no Stream video to embed: open the Webex playback page instead.
        $webexnosync = (int) $help->config->platform === $help::PLATFORM_WEBEX
                && (int) $help->config->storage === $help::STORAGE_NODOWNLOAD;
        if ($webexnosync) {
            $buttons .= $OUTPUT->action_icon($recordingurl, $icon, null,
                    ['class' => $menuitemclass, 'target' => '_blank', 'rel' => 'noopener'], true);
        } else {
            $buttons .= $OUTPUT->action_icon($recordingurl, $icon, null,
                    ['class' => $menuitemclass . ' preview-mode', 'data-jwt' => $jwt], true);
        }
    }

    // Visible button.
    if ($row['visible']) {
        $icon = $icons['hide'];
        $row['visible'] = 0;
    } else {
        $icon = $icons['show'];
        $row['visible'] = 1;
    }
    $visiblebtn = $OUTPUT->action_icon(new moodle_url('/local/stream/index.php',
            ['action' => 'hide', 'id' => $row['id'], 'visible' => $row['visible']]), $icon,
            new confirm_action(get_string('areyousure', 'local_stream')));

    if ($help->has_capability_to_edit()) {
        $icon = $icons['course'];
        $buttons .= $OUTPUT->action_icon(new moodle_url('/local/stream/embed.php',
                ['id' => $row['id']]),
                $icon, null,
                ['class' => $menuitemclass], true);

        $icon = $icons['delete'];
        $buttons .= $OUTPUT->action_icon(new moodle_url('/local/stream/index.php',
                ['action' => 'delete', 'id' => $row['id']]),
                $icon,
                new confirm_action(get_string('areyousure', 'local_stream')),
                ['class' => $menuitemclass], true);

        $icon = $icons['download'];
        $buttons .= $OUTPUT->action_icon(new moodle_url('/local/stream/index.php',
                ['action' => 'download', 'id' => $row['id']]), $icon, null,
                ['class' => $menuitemclass], true);

        $icon = $icons['restore'];
        $buttons .= $OUTPUT->action_icon(new moodle_url('/local/stream/index.php',
                ['action' => 'recover', 'id' => $row['id'], 'sesskey' => sesskey()]),
                $icon,
                new confirm_action(get_string('confirmrecover', 'local_stream')),
                ['class' => $menuitemclass], true);

        $icon = $icons['logs'];
        $buttons .= $OUTPUT->action_icon(new moodle_url('/local/stream/logs.php', ['id' => $row['id']]),
                $icon, null, ['class' => $menuitemclass], true);
    }

    $coursepage = '-';
    if ($row['course']) {
        $course = $DB->get_record('course', ['id' => $row['course']]);
        if ($course) {
            $coursepage = html_writer::link(new moodle_url('/course/view.php', ['id' => $row['course']]),
                    $course->fullname);
        }
    }

    if ($row['status'] == $help::MEETING_STATUS_INVALID) {
        $statusiconname = 'warning';
    } else if ($row['status'] == $help::MEETING_STATUS_DELETED) {
        $statusiconname = 'risk_dataloss';
    } else if ($row['status'] == $help::MEETING_STATUS_READY) {
        $statusiconname = 'valid';
    } else if ($row['status'] == $help::MEETING_STATUS_PROCESS || $row['status'] == $help::MEETING_STATUS_QUEUE) {
        $statusiconname = 'progressbar';
    } else {
        $statusiconname = 'invalid';
    }
    if ($locked) {
        $statusicon = $OUTPUT->render($icons[$statusiconname]);
    } else {
        $statusicon = $OUTPUT->action_icon(new moodle_url('/local/stream/meeting.php',
                ['id' => $row['id'], 'sesskey' => sesskey()]), $icons[$statusiconname]);
    }
    $statusicon .= ' ' . s($help->recording_status_label((int) $row['status']));

    if ($locked) {
        $buttons = html_writer::span(
                $OUTPUT->pix_icon('t/locked', get_string('recordinglocked', 'local_stream')) . ' ' .
                get_string('recordinglocked', 'local_stream'),
                'text-muted'
        );
    } else {
        $buttons = '<div class="btn-group" role="group">' .
                '<button id="btnGroupDrop" type="button" class="btn btn-secondary dropdown-toggle ' .
                'advanced-menu" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">' . get_string('choose') . '
        </button>
        <div class="dropdown-menu dropdown-menu-right" aria-labelledby="btnGroupDrop">
          ' . $buttons . '
        </div>
      </div>';
    }

    // Reference to zoom report.
    if ($row['participants']) {
        $zoom = $DB->get_record('zoom', ['meeting_id' => $row['meetingid']]);
        if ($zoom) {
            $cm = get_coursemodule_from_instance('zoom', $zoom->id);
            if ($cm) {
                $row['participants'] = html_writer::link(new moodle_url('/mod/zoom/participants.php',
                        ['id' => $cm->id, 'uuid' => $meetingdata->uuid]),
                        $row['participants']);
            }
        }
    }

    $inplace = [];
    $inplace['topic'] = new \core\output\inplace_editable(
            'local_stream',
            'topic',
            $row['id'],
            $help->has_capability_to_edit(),
            format_string($row['topic']),
            $row['topic'],
            get_string('sectionheadingedit', 'quiz', $row['topic']),
            get_string('sectionheadingedit', 'quiz', $row['topic'])
    );

    $row['topic'] = $OUTPUT->render($inplace['topic']);
    $row['starttime'] = userdate(strtotime($row['starttime']));

    $usersaccount = $DB->get_record('user', ['email' => $row['email']]);
    if ($usersaccount) {
        $row['email'] =
                html_writer::link(new moodle_url('/user/profile.php', ['id' => $usersaccount->id]),
                        fullname($usersaccount));
    }

    $selectbox = '';
    if ($issiteadmin) {
        $selectbox = html_writer::checkbox('recordingids[]', (int) $row['id'], false, '', [
                'aria-label' => get_string('recoverselected', 'local_stream') . ' ' . $row['id'],
        ]);
    }

    if ($help->has_capability_to_edit()) {
        $cells = [
                $row['id'],
                $statusicon,
                $coursepage,
                html_writer::link(new moodle_url('meeting.php', ['id' => $row['id'], 'sesskey' => sesskey()]),
                        $row['meetingid']),
                $row['starttime'],
                $row['topic'],
                $row['email'],
                $row['duration'],
                number_format(($recordingdata->file_size / (1024 * 1024)), 2) . 'MB',
                $row['participants'],
                $row['views'],
                $visiblebtn,
                $buttons,
        ];
    } else {
        $cells = [
                $row['id'],
                $statusicon,
                $coursepage,
                $row['meetingid'],
                $row['starttime'],
                $row['topic'],
                $row['duration'],
                $buttons,
        ];
    }
    if ($issiteadmin) {
        array_unshift($cells, $selectbox);
    }
    $table->rowclasses[] = $locked ? 'dimmed_text' : '';
    $table->data[] = $cells;
}

echo $OUTPUT->header();

if (isset($searchcount)) {
    echo $OUTPUT->heading($searchcount . ' / ' . $recordingscount . ' ' .
            get_string('recordings', 'local_stream'), 2);
    $recordingscount = $searchcount;
} else {
    echo $OUTPUT->heading($recordingscount . ' ' . get_string('recordings', 'local_stream'), 2);
}

echo $OUTPUT->paging_bar($recordingscount, $page, $perpage, $baseurl);

if ($issiteadmin) {
    $sizeoptions = [];
    foreach ($allowedperpage as $size) {
        $sizeoptions[$size] = (string) $size;
    }
    echo html_writer::start_tag('form', [
            'method' => 'get',
            'action' => (new moodle_url('/local/stream/index.php'))->out(false),
            'class' => 'local-stream-perpage mb-3 d-flex align-items-center',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'page', 'value' => 0]);
    if ($courseid) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'course', 'value' => $courseid]);
    }
    echo html_writer::label(get_string('recordingsperpage', 'local_stream'), 'local-stream-perpage', false, [
            'class' => 'mb-0 mr-2',
    ]);
    echo html_writer::select($sizeoptions, 'perpage', (int) $perpage, false, [
            'id' => 'local-stream-perpage',
            'class' => 'form-select w-auto',
            'onchange' => 'this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit();',
    ]);
    echo html_writer::end_tag('form');
}

$form->set_data((object) ['recstatus' => (int) ($meetingsfiltering['recstatus'] ?? -1)]);
$form->display();

if ($issiteadmin) {
    $recoverbutton = html_writer::tag('button', get_string('recoverselected', 'local_stream'), [
            'type' => 'submit',
            'class' => 'btn btn-primary mb-3',
    ]);
    echo html_writer::start_tag('form', [
            'method' => 'post',
            'action' => $baseurl->out(false),
            'id' => 'local-stream-bulk-recover',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'recoverbulk']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'page', 'value' => $page]);
    echo $recoverbutton;
}

echo html_writer::table($table);

if ($issiteadmin) {
    echo $recoverbutton;
    echo html_writer::end_tag('form');
    $bulkstrings = json_encode([
            'title' => get_string('recoverselected', 'local_stream'),
            'confirm' => get_string('confirmrecoverbulk', 'local_stream'),
            'none' => get_string('recoverselectednone', 'local_stream'),
            'yes' => get_string('actionrecover', 'local_stream'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
    $PAGE->requires->js_amd_inline("
        require(['core/notification'], function(notification) {
            var form = document.getElementById('local-stream-bulk-recover');
            var strings = $bulkstrings;
            if (!form) {
                return;
            }
            var selectall = document.getElementById('local-stream-select-all');
            if (selectall) {
                selectall.addEventListener('change', function() {
                    form.querySelectorAll('input[name=\"recordingids[]\"]').forEach(function(box) {
                        box.checked = selectall.checked;
                    });
                });
            }
            form.addEventListener('submit', function(event) {
                if (form.dataset.confirmed === '1') {
                    return;
                }
                event.preventDefault();
                var checked = form.querySelectorAll('input[name=\"recordingids[]\"]:checked');
                if (!checked.length) {
                    notification.alert(strings.title, strings.none);
                    return;
                }
                notification.saveCancelPromise(strings.title, strings.confirm, strings.yes).then(function() {
                    form.dataset.confirmed = '1';
                    form.submit();
                    return;
                }).catch(function() {
                    return;
                });
            });
        });
    ");
}

echo $OUTPUT->paging_bar($recordingscount, $page, $perpage, $baseurl);
echo $OUTPUT->footer();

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
 * local_stream download recordings.
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stream\task;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/local/stream/locallib.php');

/**
 * scheduled_task functions
 *
 * @package    local_stream
 * @category   admin
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @since      Moodle 3.0
 */
class upload extends \core\task\scheduled_task {

    /** @var int[]|null When set, only these recording ids are uploaded. */
    public $recordingids = null;

    /**
     * Return the task's name as shown in admin screens.
     *
     * @return string
     */
    public function get_name() {
        return get_string('downloadrecordings', 'local_stream');
    }

    /**
     * Execute the task.
     */
    public function execute() {
        global $DB, $CFG;

        $help = new \local_stream_help();
        $task = new \local_stream\task\notifications();
        if (!empty($this->recordingids)) {
            list($insql, $inparams) = $DB->get_in_or_equal($this->recordingids, SQL_PARAMS_NAMED);
            $meetings = $DB->get_records_select('local_stream_rec', "id $insql", $inparams);
        } else {
            $meetings = $DB->get_records_list('local_stream_rec', 'status',
                    [$help::MEETING_STATUS_PROCESS, $help::MEETING_STATUS_QUEUE]);
        }
        if (!$meetings) {
            mtrace('Task: No meetings were found.');
            return true;
        }

        $totalcount = count($meetings);
        mtrace('Task: Found ' . $totalcount . ' meetings');

        $index = 0;
        foreach ($meetings as $meeting) {
            $index++;
            $topicline = trim(preg_replace('/\s+/u', ' ', (string) $meeting->topic) ?? (string) $meeting->topic);

            if ($meeting->tries > 2 && $meeting->status == $help::MEETING_STATUS_PROCESS) {
                $meeting->status = $help::MEETING_STATUS_INVALID;
                $DB->update_record('local_stream_rec', $meeting);

                mtrace('Task: File corrupted #' . $meeting->id);
                continue;
            }

            $recordingdata = json_decode($meeting->recordingdata);
            $meetingdata = json_decode($meeting->meetingdata);
            if (!is_object($recordingdata)) {
                mtrace('Task Error: Invalid recordingdata JSON for meeting ID #' . $meeting->id);
                continue;
            }

            // Meeting data for stream.
            $stream = [];
            $course = null;

            // Webex.
            if ($help->config->platform == $help::PLATFORM_WEBEX) {
                if (!empty($recordingdata->temporaryDirectDownloadLinks->recordingDownloadLink)) {
                    $recordingdata->download_url = $recordingdata->temporaryDirectDownloadLinks->recordingDownloadLink;
                }
            }

            // Zoom.
            if ($help->config->platform == $help::PLATFORM_ZOOM) {
                if ($zoom = $DB->get_record('zoom', ['meeting_id' => $meeting->meetingid])) {
                    if ($zoom->course && $course = get_course($zoom->course)) {
                        $stream['tags'] = $help->get_category_tree($course->category);
                        $course->page = new \moodle_url('/course/view.php', ['id' => $course->id]);
                        $stream['description'] =
                                '[Zoom] Meeting#' . $meeting->meetingid . "\n\n" . $course->fullname . "\n" . $course->page . "\n";
                        $stream['coursename'] = $course->fullname;
                        $stream['courseid'] = $course->id;
                    }
                }
            }

            // Teams.
            if ($help->config->platform == $help::PLATFORM_TEAMS) {
                $courseid = (int) $meeting->course;
                if ($courseid <= 0) {
                    $coursedata = $help->teams_course_data($meeting->topic);
                    $courseid = (int) $coursedata['courseid'];
                }
                if ($courseid > 0 && $DB->record_exists('course', ['id' => $courseid])) {
                    $course = get_course($courseid);
                    $stream['tags'] = $help->get_category_tree($course->category);
                    $course->page = new \moodle_url('/course/view.php', ['id' => $course->id]);
                    $stream['description'] =
                            '[Teams] ' . $meeting->topic . "\n\n" . $course->fullname . "\n" . $course->page . "\n";
                    $stream['coursename'] = $course->fullname;
                    $stream['courseid'] = $course->id;
                }
            }

            // Unicko.
            if ($help->config->platform == $help::PLATFORM_UNICKO) {
                $module = $DB->get_record('modules', ['name' => 'lti']);
                if ($module && isset($recordingdata->instanceid) && $recordingdata->instanceid) {
                    if ($cm = $DB->get_record('course_modules',
                            ['instance' => $recordingdata->instanceid, 'module' => $module->id])) {
                        if ($course = get_course($cm->course)) {
                            $stream['tags'] = $help->get_category_tree($course->category);
                            $course->page = new \moodle_url('/course/view.php', ['id' => $course->id]);
                            $stream['description'] =
                                    '[Unicko] Meeting#' . $meeting->meetingid . "\n\n" . $course->fullname . "\n" . $course->page .
                                    "\n";
                            $stream['coursename'] = $course->fullname;
                            $stream['courseid'] = $course->id;
                        }
                    }
                }
            }

            // Fallback: course already stored on the local_stream_rec row (e.g. manual assign).
            if (!$course && !empty($meeting->course) && $DB->record_exists('course', ['id' => (int) $meeting->course])) {
                $course = get_course((int) $meeting->course);
                $stream['tags'] = $help->get_category_tree($course->category);
                $course->page = new \moodle_url('/course/view.php', ['id' => $course->id]);
                $stream['description'] = $meeting->topic . "\n\n" . $course->fullname . "\n" . $course->page . "\n";
                $stream['coursename'] = $course->fullname;
                $stream['courseid'] = $course->id;
            }

            // Stream storage: optionally upload only recordings linked to a Moodle course (for embed).
            $uploadonlywithcourse = !empty($help->config->uploadonlywithcourse);
            $storagestream = ((int) $help->config->storage === $help::STORAGE_STREAM);
            if ($storagestream && $uploadonlywithcourse && !$course) {
                mtrace('Task: Skipping upload #' . $meeting->id
                        . ' — no Moodle course assigned (uploadonlywithcourse)'
                        . ' topic="' . $meeting->topic . '"'
                        . ' email=' . $meeting->email);
                continue;
            }

            // Closed Caption.
            if (is_object($meetingdata) && !empty($meetingdata->uuid)) {
                $closedcaption =
                        $DB->get_record('local_stream_cc',
                                ['meetingid' => $meeting->meetingid, 'uuid' => $meetingdata->uuid]);
                if ($closedcaption) {
                    $stream['ccurl'] = $closedcaption->downloadurl;
                }
            }

            // Stream Upload.
            $stream['topic'] = $meeting->topic;
            $stream['email'] = $meeting->email;

            $user = $DB->get_record('user', ['email' => $meeting->email]);
            if ($user) {
                $stream['firstname'] = $user->firstname;
                $stream['lastname'] = $user->lastname;
                $stream['username'] = $user->username;
            }

            if ($help->config->platform == $help::PLATFORM_ZOOM) {
                $meeting = $help->prepare_zoom_recording_download($meeting);
                $recordingdata = json_decode($meeting->recordingdata);
                if (!is_object($recordingdata)) {
                    mtrace('Task Error: Invalid recordingdata JSON for meeting ID #' . $meeting->id);
                    continue;
                }
            }

            $stream['downloadurl'] = $recordingdata->download_url ?? '';
            $stream['category'] = $help->config->streamcategoryid;
            // DB columns are already JSON strings — do not json_encode again (that wraps as "\"{...}\"").
            $stream['recordingdata'] = is_string($meeting->recordingdata)
                    ? $meeting->recordingdata
                    : json_encode($meeting->recordingdata);
            $stream['meetingdata'] = is_string($meeting->meetingdata)
                    ? $meeting->meetingdata
                    : json_encode($meeting->meetingdata);
            $stream['hostname'] = rtrim((string) $CFG->wwwroot, '/');

            if ($course && isset($course->id)) {
                $context = \context_course::instance($course->id);
                $tags = \core_tag_tag::get_item_tags('core', 'course', $course->id, $context->id);
                if ($tags) {
                    if (!empty($stream['tags'])) {
                        $stream['tags'] = json_decode($stream['tags']);
                    } else {
                        $stream['tags'] = [];
                    }

                    foreach ($tags as $tag) {
                        $stream['tags'][] = $tag->name;
                    }

                    $stream['tags'] = json_encode($stream['tags']);
                }
            }

            if (!$stream['downloadurl']) {
                mtrace('Task Error: Download URL is missing for meeting ID #' . $meeting->id);
                continue;
            }

            $videoid = 0;
            if (!empty($recordingdata->download_url)) {
                // Mark as in-progress so a stuck run is visible in the DB.
                $meeting->status = $help::MEETING_STATUS_PROCESS;
                $meeting->tries = ((int) $meeting->tries) + 1;
                $DB->update_record('local_stream_rec', $meeting);

                $videoid = $help->upload_stream($stream);
            }

            if ($videoid) {
                $meeting->streamid = $videoid;
                $meeting->status = $help::MEETING_STATUS_READY;
                $DB->update_record('local_stream_rec', $meeting);

                $user = $DB->get_record('user', ['email' => $meeting->email]);
                if ($task && $user) {
                    $videourl = $help->config->streamurl . '/watch/' . $videoid;
                    $task->set_custom_data([
                            'userid' => $user->id,
                            'courseid' => SITEID,
                            'meetingid' => $meeting->id,
                            'date' => userdate(strtotime($meeting->starttime), '%d/%m/%Y'),
                            'time' => userdate(strtotime($meeting->starttime), '%H:%M'),
                            'topic' => $meeting->topic,
                            'videourl' => $videourl]);
                    \core\task\manager::queue_adhoc_task($task);
                }

                mtrace('Task: ' . $index . '/' . $totalcount
                        . ' #' . $meeting->id
                        . ' streamid=' . $videoid
                        . ($course ? ' course=' . $course->id : '')
                        . (isset($stream['ccurl']) ? ' cc' : '')
                        . ' topic="' . $topicline . '"'
                        . ' email=' . $meeting->email);
            } else {
                mtrace('Task: ' . $index . '/' . $totalcount
                        . ' #' . $meeting->id
                        . ' upload failed'
                        . ' topic="' . $topicline . '"'
                        . ' email=' . $meeting->email);
            }
        }

        mtrace('Task: Upload run finished (' . $totalcount . ' meetings processed).');
        return true;
    }
}

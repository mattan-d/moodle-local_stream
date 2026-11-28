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
 * Lib
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/lib/formslib.php');
require_once(__DIR__ . '/locallib.php');

/**
 * Meeting form
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_stream_meeting_form extends moodleform {

    /**
     * Define the form elements for the plugin settings.
     */
    public function definition() {

        $mform =& $this->_form;

        $mform->addElement('header', 'meeting', get_string('meeting', 'local_stream'));
        $mform->addElement('static', 'topic', get_string('topic', 'local_stream'), 'readonly');
        $mform->addElement('static', 'email', get_string('email', 'local_stream'), 'readonly');
        $mform->addElement('static', 'dept', get_string('department', 'local_stream'), 'readonly');
        $mform->addElement('static', 'starttime', get_string('starttime', 'local_stream'), 'readonly');
        $mform->addElement('static', 'endtime', get_string('endtime', 'local_stream'), 'readonly');
        $mform->addElement('static', 'duration', get_string('duration', 'local_stream'), 'readonly');
        $mform->addElement('static', 'participants', get_string('participants', 'local_stream'), 'readonly');
        $mform->addElement('textarea', 'embeddingcode', get_string('embeddingsettings', 'local_stream'),
                'readonly wrap="virtual" rows="5" cols="5"');

        $mform->addElement('header', 'extrafields', get_string('extrafields', 'local_stream'));
        $mform->addElement('static', 'extra_uuid', get_string('uuid', 'local_stream'), 'readonly');
        $mform->addElement('static', 'extra_host', get_string('host', 'local_stream'), 'readonly');
        $mform->addElement('static', 'extra_user_type', get_string('user_type', 'local_stream'), 'readonly');
        $mform->addElement('static', 'extra_has_screen_share', get_string('has_screen_share', 'local_stream'),
                'readonly');
        $mform->addElement('static', 'extra_audio_quality', get_string('audio_quality', 'local_stream'), 'readonly');
        $mform->addElement('static', 'extra_video_quality', get_string('video_quality', 'local_stream'), 'readonly');

        $mform->addElement('header', 'recording', get_string('recording', 'local_stream'));
        $mform->addElement('static', 'recording_type', get_string('recording_type', 'local_stream'), 'readonly');
        $mform->addElement('static', 'recording_start', get_string('starttime', 'local_stream'), 'readonly');
        $mform->addElement('static', 'recording_end', get_string('endtime', 'local_stream'), 'readonly');
        $mform->addElement('static', 'file_extension', get_string('file_extension', 'local_stream'), 'readonly');
        $mform->addElement('static', 'file_size', get_string('file_size', 'local_stream'), 'readonly');
        $mform->addElement('static', 'status', get_string('status', 'local_stream'), 'readonly');

        $mform->addElement('cancel', 'cancel', get_string('back'));
        $mform->closeHeaderBefore('cancel');
    }

    /**
     * Set the data to be eventually rendered.
     *
     * @param object $data
     */
    public function set_data($data) {
        global $DB, $help, $id;

        $meeting = $DB->get_record('local_stream_rec', ['id' => $id]);

        if ($help->recording_locked_for_student($meeting)) {
            $data->embeddingcode = get_string('recordinglocked', 'local_stream');
        } else {
            $recordingurl = $help->get_meeting($meeting);
            $data->embeddingcode .= '<video controls="true" controlsList="nodownload" oncontextmenu="return false;"><source src="' .
                    $recordingurl . '">' . $recordingurl .
                    '</video>';
        }

        foreach (json_decode($data->recordingdata) as $key => $value) {
            $data->$key = $value;
        }

        foreach (json_decode($data->meetingdata) as $key => $value) {
            $key = 'extra_' . $key;
            $data->$key = $value;
        }

        parent::set_data($data);
    }
}

/**
 * Filters form
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_stream_form extends moodleform {

    /**
     * Define the form elements for the plugin settings.
     */
    public function definition() {
        global $USER;

        $help = new \local_stream_help();

        $mform =& $this->_form;

        $mform->addElement('header', 'filters', get_string('filters', 'local_stream'));

        $mform->addElement('text', 'topic', get_string('topic', 'local_stream'), 'size=40');
        $mform->setType('topic', PARAM_TEXT);

        $courses = $help->get_courses();
        $options = [
                'multiple' => false,
                'showsuggestions' => true,
        ];

        $mform->addElement('autocomplete', 'course', get_string('course'), $courses, $options);

        if (is_siteadmin($USER)) {
            $mform->addElement('autocomplete', 'email', get_string('user'), $help->get_users(),
                    ['multiple' => false, 'showsuggestions' => true]);
            $mform->setAdvanced('email');

        }

        $mform->addElement('text', 'meeting', get_string('meetingid', 'local_stream'));
        $mform->setDefault('meeting', '');
        $mform->setType('meeting', PARAM_TEXT);
        $mform->setAdvanced('meeting');

        if ($help->has_capability_to_edit()) {
            $mform->addElement('select', 'recstatus', get_string('status'), $help->recording_status_options());
            $mform->setDefault('recstatus', -1);
            $mform->setType('recstatus', PARAM_INT);

            $mform->addElement('select', 'visible', get_string('visible'),
                    [0 => get_string('all'), 1 => get_string('show'), 2 => get_string('hide')]);
            $mform->setAdvanced('visible');

            $mform->addElement('select', 'duration', get_string('duration', 'local_stream'),
                    [0 => get_string('all'), 60 => 60 . ' ' . get_string('seconds'), 300 => 5 . ' ' . get_string('minutes')]);
            $mform->setAdvanced('duration');
        }

        $mform->addElement('date_time_selector', 'starttime', get_string('starttime', 'local_stream'));
        $mform->addHelpButton('starttime', 'startdate');
        $date = (new \DateTime())->setTimestamp(usergetmidnight(time()));
        $date->modify('-1 year');
        $mform->setDefault('starttime', $date->getTimestamp());
        $mform->setAdvanced('starttime');

        $mform->addElement('date_time_selector', 'endtime', get_string('endtime', 'local_stream'));
        $mform->setAdvanced('endtime');

        $this->add_action_buttons(true, get_string('search'));

        if ($help->has_capability_to_edit()) {
            $ssourl = new moodle_url('/local/stream', ['action' => 'sso']);
            $mform->addElement('html',
                    '<div class="mb-4"><a href="' . $ssourl . '" class="btn btn-primary" target="_blank">' .
                    get_string('streamdashboard', 'local_stream') . '</a></div>');
        }
    }
}

/**
 * Embed form
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_stream_embed_form extends moodleform {

    /**
     * Define the form elements for the plugin settings.
     */
    public function definition() {
        global $DB, $USER;

        $help = new \local_stream_help();
        $mform =& $this->_form;

        $mform->addElement('header', 'embedvideo', get_string('embeddedrecordings', 'local_stream'));

        $mform->addElement('hidden', 'id');
        $mform->addElement('static', 'topic', get_string('topic', 'local_stream'), ['size' => 120]);
        $mform->addElement('static', 'duration', get_string('duration', 'local_stream'), ['size' => 120]);

        if (isset($mform->participant) && $mform->participant) {
            $mform->addElement('static', 'participants', get_string('participants', 'local_stream'),
                    ['size' => 120]);
        }

        $courses = $help->get_courses();
        $options = [
                'multiple' => false,
        ];

        $mform->addElement('autocomplete', 'course', get_string('course'), $courses, $options);

        $buttonarray = [];
        $classarray = ['class' => 'form-submit'];

        $buttonarray[] = &$mform->createElement('submit', 'saveandreturn', get_string('savechangesandreturn'), $classarray);
        $buttonarray[] = &$mform->createElement('submit', 'saveanddisplay', get_string('savechangesanddisplay'), $classarray);
        $buttonarray[] = &$mform->createElement('cancel');
        $mform->addGroup($buttonarray, 'buttonar', '', [' '], false);
        $mform->closeHeaderBefore('buttonar');
    }
}

/**
 * Update an inplace editable field in the local Stream plugin.
 *
 * This function updates the specified field (itemtype) with a new value for the given item ID (itemid)
 * in the 'local_stream_rec' table.
 *
 * @param string $itemtype The type of item to be updated (e.g., 'topic').
 * @param int $itemid The ID of the item to be updated.
 * @param mixed $newvalue The new value to be set for the specified item.
 * @return \core\output\inplace_editable|null Returns an inplace_editable object if the update is successful,
 *                                             or null if the update fails.
 */
function local_stream_inplace_editable($itemtype, $itemid, $newvalue) {
    global $DB;

    $help = new \local_stream_help();

    $inplace = $DB->get_record('local_stream_rec', ['id' => $itemid]);
    if ($inplace) {
        $inplace->$itemtype = $newvalue;

        if ($inplace->moduleid) {
            $help->update_module($inplace);
        }

        $DB->update_record('local_stream_rec', $inplace);
    }

    return new \core\output\inplace_editable(
            'local_stream',
            'topic',
            $itemid,
            $help->has_capability_to_edit(),
            format_string($newvalue),
            $newvalue,
            get_string('sectionheadingedit', 'quiz', format_string($newvalue)),
            get_string('sectionheadingedit', 'quiz', format_string($newvalue))
    );
}

/**
 * Extends the course navigation with a custom link to the local Stream plugin.
 *
 * This function adds a link to the course navigation menu that directs users to
 * the Stream dashboard for the specific course. It checks if the course context
 * exists and creates a URL based on the course instance ID. The link is added
 * to the navigation tree as a settings node with an accompanying icon.
 *
 * @param global_navigation $navigation The global navigation tree.
 * @param stdClass $course The course object containing course details.
 * @param context $context The context object for the course.
 */
function local_stream_extend_navigation_course($navigation, $course, $context) {

    $label = get_string('streamdashboard', 'local_stream');
    $icon = new pix_icon('icon', $label, 'local_stream');

    $label = get_string('coursedashboard', 'local_stream');
    if (isset($context->id) && $context->id) {
        $url = new moodle_url('/local/stream', ['course' => $context->instanceid]);
    } else {
        $url = new moodle_url('/local/stream');
    }

    $navigation->add($label, $url, navigation_node::TYPE_SETTING, null, 'local_stream', $icon);
}

/**
 * URL for creating quiz questions from Stream recordings, or null if unavailable.
 *
 * @return moodle_url|null
 */
function local_stream_quiz_question_from_video_url(): ?moodle_url {
    global $PAGE;

    if ($PAGE->activityname !== 'quiz' || !$PAGE->cm) {
        return null;
    }

    $coursecontext = context_course::instance($PAGE->course->id);
    if (!has_capability('moodle/question:add', $coursecontext)) {
        return null;
    }

    $params = [
            'course' => (int) $PAGE->course->id,
            'cmid' => (int) $PAGE->cm->id,
    ];
    if ((string) $PAGE->url->out_as_local_url(false) !== '') {
        $params['returnurl'] = $PAGE->url->out_as_local_url(false);
    }

    return new moodle_url('/local/stream/question_from_video.php', $params);
}

/**
 * Adds a link under the quiz activity settings (gear) to the “questions from recordings” page.
 *
 * @param settings_navigation $navigation
 * @param context $context
 */
function local_stream_extend_settings_navigation(settings_navigation $navigation, context $context): void {
    $url = local_stream_quiz_question_from_video_url();
    if ($url === null) {
        return;
    }

    $node = $navigation->find('modulesettings', navigation_node::TYPE_SETTING);
    if (!$node) {
        return;
    }

    $node->add(
            get_string('aicreatequestionsmenu', 'local_stream'),
            $url,
            navigation_node::TYPE_SETTING,
            null,
            'local_stream_ai_questions',
            new pix_icon('icon', get_string('aicreatequestionsmenu', 'local_stream'), 'local_stream')
    );
}

/**
 * On quiz view / edit pages, inject a button beside core “Add question”.
 */
function local_stream_before_footer(): string {
    global $PAGE;

    $allowedpagetypes = ['mod-quiz-view', 'mod-quiz-edit'];
    if (!in_array($PAGE->pagetype, $allowedpagetypes, true)) {
        return '';
    }

    $url = local_stream_quiz_question_from_video_url();
    if ($url === null) {
        return '';
    }

    // js_call_amd: each array element is a separate JS argument (not one config object).
    $PAGE->requires->js_call_amd('local_stream/quiz_view_button', 'init', [
            $url->out(false),
            get_string('addquestionfromrecording', 'local_stream'),
    ]);

    return '';
}

/**
 * Preferences teachers may set for their own recording embedding.
 *
 * @return array
 */
function local_stream_user_preferences(): array {
    return \local_stream\embed_preferences::definitions();
}

/**
 * Add Stream embedding preferences to the user preferences page.
 *
 * @param navigation_node $parentnode
 * @param stdClass $user
 * @param context_user $context
 * @param stdClass $course
 * @param context_course $coursecontext
 * @return void
 */
function local_stream_extend_navigation_user_settings(navigation_node $parentnode, stdClass $user,
        context_user $context, stdClass $course, context_course $coursecontext) {
    global $PAGE, $USER;

    $onpreferencepage = $PAGE->url->compare(new moodle_url('/user/preferences.php'), URL_MATCH_BASE);
    $onstreampage = $PAGE->url->compare(new moodle_url('/local/stream/preferences.php'), URL_MATCH_BASE);
    if (!$onpreferencepage && !$onstreampage) {
        return;
    }

    if (!\local_stream\embed_preferences::user_can_have_preferences((int) $user->id)) {
        return;
    }
    if ((int) $USER->id !== (int) $user->id
            && !has_capability('moodle/user:editprofile', $context)) {
        return;
    }

    $url = new moodle_url('/local/stream/preferences.php', ['userid' => $user->id]);
    $stream = $parentnode->add(
            get_string('streampreferences', 'local_stream'),
            null,
            navigation_node::TYPE_CONTAINER,
            null,
            'local_stream_preferences'
    );
    $stream->add(
            get_string('embedpreferences', 'local_stream'),
            $url,
            navigation_node::TYPE_SETTING,
            null,
            'local_stream_embed_preferences'
    );
}

/**
 * Place an edited Stream video on the course page, directly under the original recording.
 *
 * A single-video activity gets a new activity underneath it. A playlist gets the new id
 * inserted immediately after the original. An automatic collection is left as-is and the
 * edited video is added as its own activity under that collection.
 *
 * @param int $sourceid Original video id
 * @param int $newid Edited video id
 * @param int $courseid Course the source video belongs to, or 0 for any course that embeds it
 * @param string $title Activity name, already including the edited-on date
 * @return int Number of course placements made
 */
function local_stream_embed_edited_video(int $sourceid, int $newid, int $courseid, string $title): int {
    global $DB, $CFG;

    if ($sourceid < 1 || $newid < 1 || $sourceid === $newid) {
        return 0;
    }

    require_once($CFG->dirroot . '/course/lib.php');

    $title = trim($title);
    if ($title === '') {
        $title = 'נערך בתאריך ' . userdate(time(), '%d/%m/%Y');
    }
    $title = shorten_text($title, 250, false);

    $token = '%,' . $sourceid . ',%';
    $sql = "SELECT *
              FROM {stream}
             WHERE " . $DB->sql_concat("','", 'identifier', "','") . " LIKE :token";
    $params = ['token' => $token];
    if ($courseid > 0) {
        $sql .= ' AND course = :courseid';
        $params['courseid'] = $courseid;
    }
    $records = $DB->get_records_sql($sql, $params);

    $bycourse = [];
    foreach ($records as $stream) {
        $ids = array_values(array_filter(array_map('trim', explode(',', (string) $stream->identifier)), static function($id) {
            return $id !== '' && $id !== 'auto_collection' && $id !== 'external';
        }));
        if (!in_array((string) $sourceid, $ids, true) || in_array((string) $newid, $ids, true)) {
            continue;
        }
        $cid = (int) $stream->course;
        $exact = count($ids) === 1;
        if (!isset($bycourse[$cid]) || ($exact && empty($bycourse[$cid]->exact))) {
            $stream->exact = $exact;
            $stream->parsedids = $ids;
            $bycourse[$cid] = $stream;
        }
    }

    $anchors = local_stream_edited_video_anchors($sourceid, $courseid);
    foreach ($anchors as $fallback) {
        $cid = (int) $fallback->course;
        if (isset($bycourse[$cid])) {
            continue;
        }
        $fallback->exact = true;
        $fallback->parsedids = [];
        $bycourse[$cid] = $fallback;
    }

    if (!$bycourse) {
        return 0;
    }

    $admin = get_admin();
    if (!$admin) {
        return 0;
    }
    \core\session\manager::set_user($admin);

    $placed = 0;
    foreach ($bycourse as $stream) {
        if (!empty($stream->parsedids) && count($stream->parsedids) > 1) {
            if (local_stream_insert_edited_into_playlist($stream, $sourceid, $newid, $title)) {
                $placed++;
            }
            continue;
        }
        if (local_stream_add_edited_activity($stream, $newid, $title)) {
            $placed++;
        }
    }

    return $placed;
}

/**
 * Activities that show this recording when it is not listed in an identifier.
 *
 * @param int $sourceid
 * @param int $courseid Course filter, or 0 for every course that stores this recording
 * @return stdClass[] Stream instances to place the edited video under, one per course
 */
function local_stream_edited_video_anchors(int $sourceid, int $courseid): array {
    global $DB;

    $anchors = [];
    if (!$DB->get_manager()->table_exists('local_stream_rec')) {
        return $anchors;
    }

    $params = ['streamid' => $sourceid];
    $select = 'streamid = :streamid AND course > 0';
    if ($courseid > 0) {
        $select .= ' AND course = :courseid';
        $params['courseid'] = $courseid;
    }
    $recs = $DB->get_records_select('local_stream_rec', $select, $params);
    foreach ($recs as $rec) {
        $cid = (int) $rec->course;
        if (isset($anchors[$cid])) {
            continue;
        }
        $moduleid = (int) ($rec->moduleid ?? 0);
        $stream = null;
        if ($moduleid > 0) {
            $stream = $DB->get_record('stream', ['id' => $moduleid, 'course' => $cid]);
        }
        if (!$stream) {
            $collections = $DB->get_records('stream', ['course' => $cid, 'identifier' => 'auto_collection']);
            $stream = $collections ? reset($collections) : null;
        }
        if ($stream) {
            $anchors[$cid] = $stream;
        }
    }

    return array_values($anchors);
}

/**
 * Insert the edited video immediately after the original inside a playlist activity.
 *
 * @param stdClass $stream
 * @param int $sourceid
 * @param int $newid
 * @param string $title
 * @return bool
 */
function local_stream_insert_edited_into_playlist(stdClass $stream, int $sourceid, int $newid, string $title): bool {
    global $DB;

    $ids = $stream->parsedids;
    $pos = array_search((string) $sourceid, $ids, true);
    if ($pos === false || in_array((string) $newid, $ids, true)) {
        return false;
    }
    array_splice($ids, $pos + 1, 0, [(string) $newid]);

    $order = json_decode($stream->video_order ?? '[]', true);
    if (!is_array($order)) {
        $order = [];
    }
    $order = array_values(array_map('strval', $order));
    $order = array_values(array_filter($order, static function($id) use ($newid) {
        return (string) $id !== (string) $newid;
    }));
    $orderpos = array_search((string) $sourceid, $order, true);
    if ($orderpos === false) {
        $order = $ids;
    } else {
        array_splice($order, $orderpos + 1, 0, [(string) $newid]);
    }

    $names = json_decode($stream->video_names ?? '{}', true);
    if (!is_array($names)) {
        $names = [];
    }
    $names[(string) $newid] = $title;

    $stream->identifier = implode(',', $ids);
    $stream->video_order = json_encode(array_values($order));
    $stream->video_names = json_encode($names);
    $stream->timemodified = time();
    unset($stream->exact, $stream->parsedids);

    $DB->update_record('stream', $stream);
    rebuild_course_cache((int) $stream->course, true);
    return true;
}

/**
 * Create a stream activity for the edited video directly under the original activity.
 *
 * @param stdClass $stream Original stream instance
 * @param int $newid
 * @param string $title
 * @return bool
 */
function local_stream_add_edited_activity(stdClass $stream, int $newid, string $title): bool {
    global $DB;

    $cm = get_coursemodule_from_instance('stream', $stream->id, $stream->course, false, IGNORE_MISSING);
    if (!$cm) {
        return false;
    }
    $idnumber = 'edited-' . $newid . '-' . $cm->id;
    if ($DB->record_exists('course_modules', ['course' => $stream->course, 'idnumber' => $idnumber])) {
        return false;
    }

    $section = $DB->get_record('course_sections', ['id' => $cm->section], '*', IGNORE_MISSING);
    if (!$section) {
        return false;
    }

    $moduleinfo = new stdClass();
    $moduleinfo->modulename = 'stream';
    $moduleinfo->course = (int) $stream->course;
    $moduleinfo->section = (int) $section->section;
    $moduleinfo->visible = (int) $cm->visible;
    $moduleinfo->name = $title;
    $moduleinfo->identifier = (string) $newid;
    $moduleinfo->video_order = json_encode([(string) $newid]);
    $moduleinfo->video_names = json_encode([(string) $newid => $title]);
        $moduleinfo->cmidnumber = $idnumber;
    $moduleinfo->introeditor = [
            'text' => '',
            'format' => FORMAT_HTML,
    ];

    $createdinfo = create_module($moduleinfo);
    $newcmid = (int) ($createdinfo->coursemodule ?? 0);
    if ($newcmid < 1) {
        return false;
    }

    $section = $DB->get_record('course_sections', ['id' => $section->id], '*', MUST_EXIST);
    $sequence = $section->sequence === null || $section->sequence === ''
            ? []
            : explode(',', $section->sequence);
    $sequence = array_values(array_filter($sequence, static function($id) use ($newcmid) {
        return (string) $id !== (string) $newcmid;
    }));
    $pos = array_search((string) $cm->id, $sequence, false);
    $beforemod = ($pos !== false && isset($sequence[$pos + 1])) ? (int) $sequence[$pos + 1] : null;
    $DB->set_field('course_sections', 'sequence', implode(',', $sequence), ['id' => $section->id]);
    course_add_cm_to_section((int) $stream->course, $newcmid, (int) $section->section, $beforemod);
    return true;
}

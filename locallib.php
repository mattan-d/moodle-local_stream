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
 * local_stream locallib
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/message/lib.php');

/**
 * lib functions
 *
 * @package    local_stream
 * @category   admin
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_stream_help {

    /**
     * @var stdClass Configuration for the local_stream plugin
     */
    public $config;

    /**
     * Site configuration before a per-teacher embedding override is applied.
     *
     * @var stdClass|null
     */
    private $embedconfigbaseline = null;

    /**
     * @var cache|null Cache object for the streamdata. Null until first use.
     */
    public $cache;

    /**
     * SharePoint listing: try OData $filter=createdDateTime ge … on children; auto-disabled if Graph returns an error.
     *
     * @var bool
     */
    private $teamsgraphuseserversidefilter = true;

    /**
     * Scopes Zoom reported as missing during the latest API call.
     *
     * @var string[]
     */
    private $zoomscopemissing = [];

    /**
     * Zoom embed collection override for the course-code CLI.
     *
     * null keeps the site setting. true forces one playlist activity per course.
     * false creates a separate activity and does not join an existing collection.
     *
     * @var bool|null
     */
    public $zoomembedcollection = null;

    /**
     * Constant representing the Zoom platform.
     */
    public const PLATFORM_ZOOM = 0;

    /**
     * Constant representing the Webex platform.
     */
    public const PLATFORM_WEBEX = 1;

    /**
     * Constant representing the Teams platform.
     */
    public const PLATFORM_TEAMS = 2;

    /**
     * Constant representing the Unicko platform.
     */
    public const PLATFORM_UNICKO = 3;

    /**
     * Constant representing the queue status of a meeting.
     */
    public const MEETING_STATUS_QUEUE = 0;

    /**
     * Constant representing the process status of a meeting.
     */
    public const MEETING_STATUS_PROCESS = 1;

    /**
     * Constant representing the ready status of a meeting.
     */
    public const MEETING_STATUS_READY = 2;

    /**
     * Constant representing the deleted status of a meeting.
     */
    public const MEETING_STATUS_DELETED = 5;

    /**
     * Constant representing the invalid status of a meeting.
     */
    public const MEETING_STATUS_INVALID = 6;

    /**
     * Constant representing the archive status of a meeting.
     */
    public const MEETING_STATUS_ARCHIVE = 7;

    /**
     * Storage type for no download.
     *
     * @var int
     */
    public const STORAGE_NODOWNLOAD = 3;

    /**
     * Storage type for stream.
     *
     * @var int
     */
    public const STORAGE_STREAM = 4;

    /**
     * Get the human-readable platform name.
     *
     * @return string The platform name.
     */
    public function get_platform_name() {
        switch ($this->config->platform) {
            case self::PLATFORM_ZOOM:
                return 'Zoom';
            case self::PLATFORM_WEBEX:
                return 'Webex';
            case self::PLATFORM_TEAMS:
                return 'Microsoft Teams';
            case self::PLATFORM_UNICKO:
                return 'Unicko';
            default:
                return 'Unknown';
        }
    }

    /**
     * When true (CLI --reset-status), existing recordings found during sync are re-queued
     * to the same initial status as a newly indexed recording.
     *
     * @var bool
     */
    public $resetexistingstatus = false;

    /**
     * Optional CLI filter: Zoom/Webex meeting id (numeric string).
     *
     * @var string
     */
    public $syncmeetingid = '';

    /**
     * Optional CLI filter: host email (exact, case-insensitive).
     *
     * @var string
     */
    public $syncemail = '';

    /**
     * When true, sync only meetings whose name contains a course code such as 31-2-31212.
     *
     * @var bool
     */
    public $synccoursecodesonly = false;

    /**
     * When true, remove the Zoom cloud-recording passcode before the file is saved for download.
     *
     * @var bool
     */
    public $clearrecordingpasscode = false;

    /**
     * Optional override for the Teams listing window, in days.
     * Null keeps the admin "Days to listing" setting.
     *
     * @var int|null
     */
    public $teamslistingdays = null;

    /**
     * When true (CLI --recover-trash), try to restore Zoom recordings from the recycle bin.
     *
     * @var bool
     */
    public $recoverzoomtrash = false;

    /**
     * Download that is currently streaming, so the success log can be written before the response ends.
     *
     * @var array{recid: int, detail: string}|null
     */
    private $pendingdownloadlog = null;

    /**
     * Constructor function.
     * Initializes the object by setting the 'config' property using the 'local_stream' configuration.
     */
    public function __construct() {
        $config = get_config('local_stream');
        $this->config = is_object($config) ? clone $config : new stdClass();
        self::apply_mod_zoom_credentials($this->config);
        // Cache is created on first use. Building it here breaks upgrades when the
        // definition is not registered yet, and the legacy migration only needs config.
        $this->cache = null;
    }

    /**
     * Stream data cache, created on first use.
     *
     * @return cache_application
     */
    private function streamcache() {
        if (!$this->cache) {
            $this->cache = cache::make('local_stream', 'streamdata');
        }
        return $this->cache;
    }

    /**
     * Zoom account ID, client ID and client secret saved in mod_zoom.
     *
     * @return stdClass|null Credentials when all three settings exist.
     */
    public static function mod_zoom_credentials(): ?stdClass {
        global $CFG;
        if (!is_readable($CFG->dirroot . '/mod/zoom/version.php')) {
            return null;
        }
        $zoom = get_config('zoom');
        if (!is_object($zoom)) {
            return null;
        }
        $accountid = trim((string) ($zoom->accountid ?? ''));
        $clientid = trim((string) ($zoom->clientid ?? ''));
        $clientsecret = trim((string) ($zoom->clientsecret ?? ''));
        if ($accountid === '' || $clientid === '' || $clientsecret === '') {
            return null;
        }
        return (object) [
            'accountid' => $accountid,
            'clientid' => $clientid,
            'clientsecret' => $clientsecret,
        ];
    }

    /**
     * When the platform is Zoom and mod_zoom has credentials, use those.
     *
     * @param stdClass $config local_stream configuration object.
     * @return void
     */
    public static function apply_mod_zoom_credentials(stdClass $config): void {
        $platform = (int) ($config->platform ?? self::PLATFORM_ZOOM);
        if ($platform !== self::PLATFORM_ZOOM) {
            return;
        }
        $zoom = self::mod_zoom_credentials();
        if ($zoom === null) {
            return;
        }
        $config->accountid = $zoom->accountid;
        $config->clientid = $zoom->clientid;
        $config->clientsecret = $zoom->clientsecret;
    }

    /**
     * Scopes from the token that this plugin still needs.
     *
     * Each pair is the classic name and the granular name of the same permission.
     *
     * @param string[] $granted Scopes returned by Zoom.
     * @return string[] Missing scope names, in the style of the Zoom app.
     */
    public static function missing_zoom_scopes(array $granted): array {
        $granular = false;
        foreach ($granted as $scope) {
            if (substr_count($scope, ':') >= 3) {
                $granular = true;
                break;
            }
        }
        $groups = [
            ['user:read:admin', 'user:read:list_users:admin'],
            ['recording:read:admin', 'cloud_recording:read:list_user_recordings:admin'],
            ['dashboard_meetings:read:admin', 'dashboard:read:list_meetings:admin', 'dashboard:read:admin'],
        ];
        $missing = [];
        foreach ($groups as $options) {
            if (array_intersect($options, $granted)) {
                continue;
            }
            $missing[] = $granular ? $options[1] : $options[0];
        }
        return $missing;
    }

    /**
     * Scope names named in a Zoom API error, such as "does not contain scopes:[...]".
     *
     * @param string $message Zoom error message.
     * @return string[]
     */
    public static function scopes_from_zoom_message(string $message): array {
        if (!preg_match('/scopes?\s*:\s*\[([^\]]+)\]/i', $message, $matches)) {
            return [];
        }
        $scopes = preg_split('/\s*,\s*/', $matches[1]);
        $scopes = array_map('trim', $scopes ?: []);
        return array_values(array_filter($scopes));
    }

    /**
     * Remember a missing-scope error from a Zoom response.
     *
     * @param mixed $response Decoded Zoom response.
     * @return bool True when the response is a scope error.
     */
    private function remember_zoom_scope_error($response): bool {
        if (!is_object($response) || empty($response->message)) {
            return false;
        }
        $missing = self::scopes_from_zoom_message((string) $response->message);
        if (!$missing) {
            return false;
        }
        $this->zoomscopemissing = array_values(array_unique(array_merge($this->zoomscopemissing, $missing)));
        return true;
    }

    /**
     * Check the Zoom account credentials and the scopes on the access token.
     *
     * @return stdClass ok, missing scope names, and a short error when the token request fails.
     */
    public static function zoom_connection_status(): stdClass {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $status = (object) [
            'ok' => false,
            'missing' => [],
            'error' => '',
        ];
        $config = get_config('local_stream');
        $config = is_object($config) ? clone $config : new stdClass();
        self::apply_mod_zoom_credentials($config);

        $accountid = trim((string) ($config->accountid ?? ''));
        $clientid = trim((string) ($config->clientid ?? ''));
        $clientsecret = trim((string) ($config->clientsecret ?? ''));
        if ($accountid === '' || $clientid === '' || $clientsecret === '') {
            $status->error = get_string('zoomconnectionnoconfig', 'local_stream');
            return $status;
        }

        $url = 'https://zoom.us/oauth/token?grant_type=account_credentials&account_id=' . rawurlencode($accountid);
        $curl = new \curl();
        $curl->setHeader([
            'authorization: Basic ' . base64_encode($clientid . ':' . $clientsecret),
            'Content-Type: application/json',
        ]);
        $body = $curl->post($url, null, ['RETURNTRANSFER' => true, 'CURLOPT_TIMEOUT' => 20]);
        $response = json_decode($body);
        if (!is_object($response) || empty($response->access_token)) {
            $error = '';
            if (is_object($response)) {
                $error = (string) ($response->reason ?? $response->error ?? $response->message ?? '');
            }
            if ($error === '') {
                $info = $curl->get_info();
                $error = 'HTTP ' . (int) ($info['http_code'] ?? 0);
            }
            $status->error = $error;
            return $status;
        }

        $granted = preg_split('/\s+/', trim((string) ($response->scope ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $status->missing = self::missing_zoom_scopes($granted ?: []);
        $status->ok = $status->missing === [];
        return $status;
    }

    /**
     * Status sentence for the Zoom platform settings, or an empty string when it should not be shown.
     *
     * @return string
     */
    public static function zoom_connection_message(): string {
        global $ADMIN;
        if (CLI_SCRIPT || empty($ADMIN->fulltree)) {
            return '';
        }
        if (optional_param('section', '', PARAM_SAFEDIR) !== 'local_stream_settings') {
            return '';
        }
        if ((int) get_config('local_stream', 'platform') !== self::PLATFORM_ZOOM) {
            return '';
        }
        $status = self::zoom_connection_status();
        if ($status->ok) {
            return get_string('zoomconnectionok', 'local_stream');
        }
        if (!empty($status->missing)) {
            return get_string('zoommissingscopes', 'local_stream', implode(', ', $status->missing));
        }
        return get_string('zoomconnectionfailed', 'local_stream', $status->error);
    }

    /**
     * Use this host's embedding preferences for subsequent config reads.
     *
     * Keys the teacher has not set stay at the site value. Other plugin settings are unchanged.
     *
     * @param string|null $email Meeting host email.
     * @return void
     */
    public function apply_embed_preferences_for_email(?string $email): void {
        if ($this->embedconfigbaseline === null) {
            $this->embedconfigbaseline = $this->config;
        }
        $this->config = clone $this->embedconfigbaseline;
        $userid = \local_stream\embed_preferences::userid_by_email($email);
        if ($userid) {
            \local_stream\embed_preferences::apply_to_config($this->config, $userid);
        }
    }

    /**
     * Visibility flag for a new recording, using the host's hide-from-students preference.
     *
     * @param string|null $email Meeting host email.
     * @return int 1 visible, 0 hidden.
     */
    public function recording_visible_for_host(?string $email): int {
        $this->apply_embed_preferences_for_email($email);
        return empty($this->config->hidefromstudents) ? 1 : 0;
    }

    /**
     * Initial status used when a recording first enters the system.
     *
     * @return int
     */
    public function get_initial_recording_status(): int {
        if ($this->config->storage == $this::STORAGE_NODOWNLOAD) {
            return $this::MEETING_STATUS_READY;
        }
        return $this::MEETING_STATUS_QUEUE;
    }

    /**
     * All recording statuses shown on the recordings board.
     *
     * @return int[]
     */
    public function all_recording_statuses(): array {
        return [
                self::MEETING_STATUS_QUEUE,
                self::MEETING_STATUS_PROCESS,
                self::MEETING_STATUS_READY,
                self::MEETING_STATUS_DELETED,
                self::MEETING_STATUS_INVALID,
                self::MEETING_STATUS_ARCHIVE,
        ];
    }

    /**
     * Status filter options for the recordings board. -1 means all.
     *
     * @return array<int,string>
     */
    public function recording_status_options(): array {
        return [
                -1 => get_string('all'),
                self::MEETING_STATUS_QUEUE => get_string('statusqueue', 'local_stream'),
                self::MEETING_STATUS_PROCESS => get_string('statusprocess', 'local_stream'),
                self::MEETING_STATUS_READY => get_string('statusready', 'local_stream'),
                self::MEETING_STATUS_DELETED => get_string('statusdeleted', 'local_stream'),
                self::MEETING_STATUS_INVALID => get_string('statusinvalid', 'local_stream'),
                self::MEETING_STATUS_ARCHIVE => get_string('statusarchive', 'local_stream'),
        ];
    }

    /**
     * Human-readable recording status.
     *
     * @param int $status
     * @return string
     */
    public function recording_status_label(int $status): string {
        $options = $this->recording_status_options();
        return $options[$status] ?? (string) $status;
    }

    /**
     * Format meeting details for sync/listing logs (topic, email, duration).
     *
     * @param object|null $meeting Zoom/Webex/etc meeting object
     * @return string
     */
    public function format_meeting_log_details($meeting): string {
        if (!is_object($meeting)) {
            return '';
        }

        $parts = [];
        $topic = trim((string) ($meeting->topic ?? $meeting->title ?? ''));
        if ($topic !== '') {
            $parts[] = 'topic="' . $topic . '"';
        }

        $email = trim((string) ($meeting->email ?? $meeting->hostEmail ?? ''));
        if ($email !== '') {
            $parts[] = 'email=' . strtolower($email);
        }

        $start = $meeting->start_time ?? $meeting->startTime ?? $meeting->createTime ?? '';
        if ($start !== '') {
            $ts = strtotime((string) $start);
            if ($ts) {
                $parts[] = 'date=' . userdate($ts, '%Y-%m-%d %H:%M');
            } else {
                $parts[] = 'date=' . $start;
            }
        }

        if (isset($meeting->durationSeconds) && is_numeric($meeting->durationSeconds)) {
            // Webex: duration in seconds.
            $parts[] = 'duration=' . $this->seconds_to_hms((int) $meeting->durationSeconds);
        } else if (isset($meeting->duration) && $meeting->duration !== '') {
            if (is_numeric($meeting->duration)) {
                // Zoom: duration is minutes.
                $parts[] = 'duration=' . $this->seconds_to_hms((int) $meeting->duration * 60);
            } else {
                $parts[] = 'duration=' . $meeting->duration;
            }
        }

        return $parts ? ' [' . implode(', ', $parts) . ']' : '';
    }

    /**
     * Keep only meetings matching optional CLI filters (meeting id and/or host email).
     *
     * @param array $meetings
     * @return array
     */
    public function filter_meetings_for_sync(array $meetings): array {
        $meetingid = ltrim(trim((string) $this->syncmeetingid), '#');
        $email = strtolower(trim((string) $this->syncemail));
        if ($meetingid === '' && $email === '' && !$this->synccoursecodesonly) {
            return $meetings;
        }

        $filtered = [];
        foreach ($meetings as $meeting) {
            if (!is_object($meeting)) {
                continue;
            }
            if ($meetingid !== '') {
                $id = (string) ($meeting->id ?? $meeting->meetingId ?? '');
                if ($id !== $meetingid) {
                    continue;
                }
            }
            if ($email !== '') {
                $host = strtolower(trim((string) ($meeting->email ?? $meeting->hostEmail ?? '')));
                if ($host !== $email) {
                    continue;
                }
            }
            if ($this->synccoursecodesonly) {
                global $CFG;
                require_once($CFG->dirroot . '/local/stream/classes/zoom_course_embed.php');
                $topic = (string) ($meeting->topic ?? $meeting->title ?? '');
                if (!\local_stream\zoom_course_embed::course_codes($topic)) {
                    continue;
                }
            }
            $filtered[] = $meeting;
        }

        return $filtered;
    }

    /**
     * Reset an existing local_stream_rec row to initial queue status (like a new recording).
     *
     * @param stdClass $existing DB record (must have id)
     * @param array $fields Optional extra fields to update (e.g. recordingdata, meetingdata)
     * @return bool
     */
    public function reset_recording_to_initial_status(stdClass $existing, array $fields = []): bool {
        global $DB;

        if (empty($existing->id)) {
            return false;
        }

        $update = new stdClass();
        $update->id = $existing->id;
        $update->status = $this->get_initial_recording_status();
        $update->tries = 0;

        foreach ($fields as $key => $value) {
            if ($key === 'id') {
                continue;
            }
            $update->$key = $value;
        }

        $DB->update_record('local_stream_rec', $update);
        mtrace('Task: Reset recording #' . $existing->id
                . ' (recordingid=' . ($existing->recordingid ?? '') . ')'
                . ' to initial status=' . $update->status);
        return true;
    }

    /**
     * A student can see a recording whose course activity is hidden, but cannot open it.
     *
     * The recordings-board visibility flag is ignored. The lock follows the activity
     * eye in the course. A recording with no course activity stays open.
     *
     * @param array|stdClass $row
     * @return bool
     */
    public function recording_locked_for_student($row): bool {
        if ($this->has_capability_to_edit()) {
            return false;
        }
        $activities = $this->recording_course_activities($row);
        if (!$activities) {
            return false;
        }
        foreach ($activities as $cm) {
            if (!empty($cm->visible)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Course activities that show this recording.
     *
     * @param array|stdClass $row
     * @return stdClass[] course module records keyed by id
     */
    private function recording_course_activities($row): array {
        global $DB;

        $row = (array) $row;
        $cms = [];
        $moduleid = (int) ($row['moduleid'] ?? 0);
        $courseid = (int) ($row['course'] ?? 0);
        if ($moduleid > 0 && $DB->get_manager()->table_exists('stream')) {
            $cm = get_coursemodule_from_instance('stream', $moduleid, $courseid, false, IGNORE_MISSING);
            if (!$cm && $courseid > 0) {
                $cm = get_coursemodule_from_instance('stream', $moduleid, 0, false, IGNORE_MISSING);
            }
            if ($cm) {
                $cms[$cm->id] = $cm;
            }
        }
        if ($moduleid > 0 && !$cms && (int) $this->config->platform === self::PLATFORM_TEAMS
                && $DB->get_manager()->table_exists('url')) {
            $cm = get_coursemodule_from_instance('url', $moduleid, $courseid, false, IGNORE_MISSING);
            if ($cm) {
                $cms[$cm->id] = $cm;
            }
        }

        $streamid = (int) ($row['streamid'] ?? 0);
        if ($streamid > 0 && $DB->get_manager()->table_exists('stream')) {
            $streams = $DB->get_records_sql(
                    "SELECT s.id, s.course
                       FROM {stream} s
                      WHERE CONCAT(',', REPLACE(s.identifier, ' ', ''), ',')
                            LIKE CONCAT('%,', :streamid, ',%')",
                    ['streamid' => $streamid]
            );
            foreach ($streams as $stream) {
                $cm = get_coursemodule_from_instance('stream', $stream->id, $stream->course, false, IGNORE_MISSING);
                if ($cm) {
                    $cms[$cm->id] = $cm;
                }
            }
        }

        return $cms;
    }

    /**
     * Get the meeting URL for a given recording.
     *
     * @param object $data Recording data.
     * @return mixed|string|null URL of the file or null if not found.
     */
    public function get_meeting($data) {
        global $DB;

        $meeting = $DB->get_record('local_stream_rec', ['id' => $data->id]);
        if ($meeting) {
            if ($meeting->streamid > 0) {
                return new moodle_url($this->config->streamurl . '/watch/' . $meeting->streamid);
            } else {
                $meeting->recordingdata = json_decode($meeting->recordingdata);

                // Zoom.
                if (isset($meeting->recordingdata->play_url)) {
                    return $meeting->recordingdata->play_url;
                }

                // Webex.
                if (isset($meeting->recordingdata->playbackUrl)) {
                    return $meeting->recordingdata->playbackUrl;
                }
            }
        }
    }

    /**
     * Encode UUID.
     *
     * @param string $uuid The UUID to encode.
     * @return string The encoded UUID.
     */
    public function encode_uuid($uuid) {
        return (substr($uuid, 0, 1) == '/' || strpos($uuid, '//')) ? urlencode(urlencode($uuid)) : $uuid;
    }

    /**
     * Get Zoom API token.
     *
     * @return string|null The access token if successful, otherwise null.
     */
    public function get_zoom_token() {

        $config = $this->config;

        $url = 'https://zoom.us/oauth/token?grant_type=account_credentials&account_id=' . $config->accountid;

        $options = [
                'RETURNTRANSFER' => true,
                'CURLOPT_MAXREDIRS' => 10,
                'CURLOPT_TIMEOUT' => 30,
        ];

        $header = [
                'authorization: Basic ' . base64_encode($config->clientid . ':' . $config->clientsecret),
                'Content-Type: application/json',
        ];

        $curl = new \curl();
        $curl->setHeader($header);
        $jsonresult = $curl->post($url, null, $options);
        $response = json_decode($jsonresult);

        if (!isset($response->access_token)) {
            mtrace('Task: ' . $response->error);
            return false;
        }

        return $response->access_token ?? null;
    }

    /**
     * Get the Webex API token.
     *
     * This method retrieves the Webex API token from the configuration.
     *
     * @return string The Webex API token.
     */
    public function get_webex_token() {
        return $this->config->webexjwt;
    }

    /**
     * Calls the Zoom API with the provided parameters.
     *
     * @param string $url The API endpoint (e.g., 'users/me').
     * @param array $jsondata An associative array containing data to be sent in the request body.
     * @param string $method The HTTP method for the request (default is 'GET').
     * @param bool $getinfo Whether to retrieve cURL information (default is false).
     * @param bool $debug Whether to output errors to the debugging log (default is false).
     *
     * @return mixed Returns the decoded JSON response from the Zoom API.
     * @throws Exception If an error occurs during the API request.
     */
    public function call_zoom_api($url, $jsondata = [], $method = 'get', $getinfo = false, $debug = false,
            $withinfo = false) {

        static $jwt;
        if (!isset($jwt)) {
            $jwt = $this->get_zoom_token();
        }

        $options = [
                'RETURNTRANSFER' => true,
                'CURLOPT_MAXREDIRS' => 10,
                'CURLOPT_TIMEOUT' => 30,
        ];

        $header = [
                'authorization: Bearer ' . $jwt,
                'Content-Type: application/json',
        ];

        $curl = new \curl();
        $curl->setHeader($header);
        $body = (!empty($jsondata) && in_array($method, ['patch', 'post', 'put'])) ? json_encode($jsondata) : $jsondata;
        $jsonresult = $curl->$method('https://api.zoom.us/v2/' . $url, $body, $options);
        $response = json_decode($jsonresult);

        if ($response && !empty($response->message) && $debug) {
            mtrace('Error: ' . $response->message);
        }

        $info = $curl->get_info();
        if ($withinfo) {
            return ['response' => $response, 'info' => $info];
        }

        if ($getinfo) {
            return $info;
        }

        return $response;
    }

    /**
     * Delete a Zoom cloud recording via Zoom API.
     * Used when "Delete Zoom recording after embedding" is set (e.g. 1, 3, 6, 12 hours).
     *
     * @param stdClass $meeting local_stream_rec record with meetingdata (json) and recordingid.
     * @return bool True if delete requested successfully (204), false otherwise.
     */
    public function delete_zoom_cloud_recording($meeting) {
        $meetingdata = is_string($meeting->meetingdata) ? json_decode($meeting->meetingdata) : $meeting->meetingdata;
        if (empty($meetingdata->uuid) || empty($meeting->recordingid)) {
            mtrace('delete_zoom_cloud_recording: missing uuid or recordingid for record #' . $meeting->id);
            return false;
        }
        $url = 'meetings/' . $this->encode_uuid($meetingdata->uuid) . '/recordings/' . $meeting->recordingid;
        $info = $this->call_zoom_api($url, [], 'delete', true, true);
        // Zoom returns 204 No Content on success.
        if (is_array($info) && isset($info['http_code']) && (int) $info['http_code'] === 204) {
            return true;
        }
        if (is_object($info) && !empty($info->message)) {
            mtrace('delete_zoom_cloud_recording: Zoom API error for record #' . $meeting->id . ': ' . $info->message);
        }
        return false;
    }

    /**
     * Parse Zoom storage string (e.g. "1 GB", "29 MB") to GB (float).
     *
     * @param string $s Value such as "1 GB" or "29 MB".
     * @return float|null GB value or null if unparseable.
     */
    public function parse_zoom_storage_string($s) {
        if (!is_string($s) || trim($s) === '') {
            return null;
        }
        $s = trim($s);
        if (preg_match('/^[\d.,]+$/', $s)) {
            return (float) str_replace(',', '.', $s);
        }
        if (preg_match('/^([\d.,]+)\s*(GB|MB|KB)$/i', $s, $m)) {
            $num = (float) str_replace(',', '.', $m[1]);
            switch (strtoupper($m[2])) {
                case 'GB': return $num;
                case 'MB': return $num / 1024;
                case 'KB': return $num / (1024 * 1024);
            }
        }
        return null;
    }

    /**
     * Fetch Zoom account statistics (users count, licensed vs basic, licenses in account, storage usage).
     * Requires Zoom platform to be configured and scopes: user:read:admin, report:read:admin (for storage).
     * Total licenses in account may require billing/plan scope (e.g. account:read:admin or billing:read).
     *
     * @return stdClass { total_users, licensed_users, basic_users, total_licenses_in_account, storage_used_gb, storage_total_gb, error }
     */
    public function get_zoom_account_stats() {
        $result = (object) [
            'total_users' => 0,
            'licensed_users' => 0,
            'basic_users' => 0,
            'total_licenses_in_account' => null,
            'storage_used_gb' => null,
            'storage_total_gb' => null,
            'error' => null,
        ];
        if ($this->config->platform != $this::PLATFORM_ZOOM) {
            $result->error = 'not_zoom';
            return $result;
        }
        try {
            if (!empty($this->config->accountid)) {
                $plans = $this->call_zoom_api('accounts/' . $this->config->accountid . '/plans', [], 'get', false, true);
                if ($plans && empty($plans->message)) {
                    if (isset($plans->plans) && is_array($plans->plans)) {
                        foreach ($plans->plans as $plan) {
                            if (isset($plan->plan_user_count) && $plan->plan_user_count !== null) {
                                $result->total_licenses_in_account = (int) $plan->plan_user_count;
                                break;
                            }
                            if (isset($plan->hosts) && $plan->hosts !== null) {
                                $result->total_licenses_in_account = (int) $plan->hosts;
                                break;
                            }
                        }
                    }
                    if ($result->total_licenses_in_account === null && isset($plans->plan_user_count)) {
                        $result->total_licenses_in_account = (int) $plans->plan_user_count;
                    }
                }
            }
            $nexttoken = '';
            do {
                $url = 'users?page_size=300&status=active';
                if ($nexttoken !== '') {
                    $url .= '&next_page_token=' . urlencode($nexttoken);
                }
                $response = $this->call_zoom_api($url, [], 'get', false, true);
                if (empty($response->users) && empty($response->total_records)) {
                    if (!empty($response->message)) {
                        $result->error = $response->message;
                        return $result;
                    }
                    break;
                }
                foreach ($response->users as $user) {
                    $result->total_users++;
                    $type = isset($user->type) ? (int) $user->type : 1;
                    if ($type === 2) {
                        $result->licensed_users++;
                    } else {
                        $result->basic_users++;
                    }
                }
                $nexttoken = isset($response->next_page_token) ? $response->next_page_token : '';
            } while ($nexttoken !== '');

            $to = date('Y-m-d', strtotime('-1 day'));
            $from = date('Y-m-d', strtotime('-30 days'));
            $reporturl = 'report/cloud_recording?from=' . $from . '&to=' . $to;
            $report = $this->call_zoom_api($reporturl, [], 'get', false, true);
            if (!empty($report->message)) {
                $result->storage_used_gb = null;
            } else if (!empty($report->cloud_recording_storage)) {
                $last = end($report->cloud_recording_storage);
                $usedgb = null;
                if (isset($last->usage) && $last->usage !== '') {
                    $usedgb = $this->parse_zoom_storage_string($last->usage);
                }
                if ($usedgb === null && (isset($last->plan_usage) || isset($last->free_usage))) {
                    $usedgb = 0;
                    if (isset($last->plan_usage)) {
                        $p = $this->parse_zoom_storage_string($last->plan_usage);
                        if ($p !== null) {
                            $usedgb += $p;
                        }
                    }
                    if (isset($last->free_usage)) {
                        $f = $this->parse_zoom_storage_string($last->free_usage);
                        if ($f !== null) {
                            $usedgb += $f;
                        }
                    }
                }
                $result->storage_used_gb = $usedgb !== null ? round($usedgb, 2) : null;
            }
        } catch (\Exception $e) {
            $result->error = $e->getMessage();
        }
        return $result;
    }

    /**
     * Get Zoom user details (includes last_login_time, type). For revoke-inactive-license checks.
     *
     * @param string $userid Zoom user id or email.
     * @return stdClass|null User object or null on error.
     */
    public function get_zoom_user($userid) {
        if ($this->config->platform != $this::PLATFORM_ZOOM) {
            return null;
        }
        $response = $this->call_zoom_api('users/' . $userid, [], 'get', false, true);
        if (!empty($response->message) || empty($response->id)) {
            return null;
        }
        return $response;
    }

    /**
     * List Zoom groups.
     *
     * @return array|null Array of group objects or null on error (e.g. missing scope group:read:admin).
     */
    public function get_zoom_groups() {
        if ($this->config->platform != $this::PLATFORM_ZOOM) {
            return [];
        }
        $response = $this->call_zoom_api('groups?page_size=300', [], 'get', false, true);
        if ($response === null || !empty($response->message)) {
            return null;
        }
        return isset($response->groups) && is_array($response->groups) ? $response->groups : [];
    }

    /**
     * Get Zoom group members user IDs.
     *
     * @param string $groupid Zoom group id.
     * @return array|null Array of user ids in group, or null on error.
     */
    public function get_zoom_group_member_user_ids($groupid) {
        if ($this->config->platform != $this::PLATFORM_ZOOM || $groupid === '') {
            return [];
        }
        $userids = [];
        $nexttoken = '';
        do {
            $url = 'groups/' . $groupid . '/members?page_size=300';
            if ($nexttoken !== '') {
                $url .= '&next_page_token=' . urlencode($nexttoken);
            }
            $response = $this->call_zoom_api($url, [], 'get', false, true);
            if ($response === null || !empty($response->message)) {
                return null;
            }
            if (!empty($response->members) && is_array($response->members)) {
                foreach ($response->members as $m) {
                    if (!empty($m->id)) {
                        $userids[(string) $m->id] = true;
                    }
                }
            }
            $nexttoken = isset($response->next_page_token) ? $response->next_page_token : '';
        } while ($nexttoken !== '');

        return array_keys($userids);
    }

    /**
     * Get set of Zoom user ids that are currently in a live meeting (dashboard API).
     * Returns null if API fails (e.g. missing scope dashboard_meetings:read:admin).
     *
     * @return array|null Array of user ids in live meetings, or null on error.
     */
    public function get_zoom_live_meeting_participant_user_ids() {
        if ($this->config->platform != $this::PLATFORM_ZOOM) {
            return [];
        }
        $userids = [];
        try {
            $from = date('Y-m-d');
            $to = $from;
            $url = 'metrics/meetings?type=live&from=' . $from . '&to=' . $to . '&page_size=300';
            $response = $this->call_zoom_api($url, [], 'get', false, true);
            if (!empty($response->message)) {
                return null;
            }
            $meetings = isset($response->meetings) ? $response->meetings : [];
            foreach ($meetings as $meeting) {
                $meetingid = isset($meeting->uuid) ? $meeting->uuid : (isset($meeting->id) ? $meeting->id : null);
                if (!$meetingid) {
                    continue;
                }
                $participantsurl = 'metrics/meetings/' . $this->encode_uuid($meetingid) . '/participants?type=live&page_size=300';
                $parts = $this->call_zoom_api($participantsurl, [], 'get', false, true);
                if (!empty($parts->message) || empty($parts->participants)) {
                    continue;
                }
                foreach ($parts->participants as $p) {
                    $uid = isset($p->user_id) ? $p->user_id : (isset($p->id) ? $p->id : null);
                    if ($uid) {
                        $userids[$uid] = true;
                    }
                }
            }
        } catch (\Exception $e) {
            return null;
        }
        return array_keys($userids);
    }

    /**
     * Get scheduled meetings for a user that start within the next N hours.
     *
     * @param string $userid Zoom user id or email.
     * @param int $hours Number of hours ahead to check.
     * @return array List of meetings (with start_time).
     */
    public function get_zoom_user_scheduled_meetings_next_hours($userid, $hours) {
        if ($this->config->platform != $this::PLATFORM_ZOOM || $hours < 1) {
            return [];
        }
        $response = $this->call_zoom_api('users/' . $userid . '/meetings?type=scheduled&page_size=100', [], 'get', false, true);
        if (!empty($response->message) || empty($response->meetings)) {
            return [];
        }
        $deadline = time() + ($hours * 3600);
        $upcoming = [];
        foreach ($response->meetings as $m) {
            if (empty($m->start_time)) {
                continue;
            }
            $start = is_numeric($m->start_time) ? (int) $m->start_time : strtotime($m->start_time);
            if ($start !== false && $start <= $deadline && $start >= time() - 300) {
                $upcoming[] = $m;
            }
        }
        return $upcoming;
    }

    /**
     * Revoke Zoom license: set user type to Basic (1). Requires user:write:admin.
     *
     * @param string $userid Zoom user id or email.
     * @return bool True on success.
     */
    public function revoke_zoom_user_license($userid) {
        if ($this->config->platform != $this::PLATFORM_ZOOM) {
            return false;
        }
        $response = $this->call_zoom_api('users/' . $userid, ['type' => 1], 'patch', false, true);
        if ($response === null || !empty($response->message)) {
            mtrace('revoke_zoom_user_license: ' . $response->message . ' for user ' . $userid);
            return false;
        }
        return true;
    }

    /**
     * Grant Zoom license: set user type to Licensed (2). Requires user:write:admin.
     *
     * @param string $userid Zoom user id or email.
     * @return bool True on success.
     */
    public function grant_zoom_user_license($userid) {
        if ($this->config->platform != $this::PLATFORM_ZOOM) {
            return false;
        }
        $response = $this->call_zoom_api('users/' . $userid, ['type' => 2], 'patch', false, true);
        if ($response === null || !empty($response->message)) {
            mtrace('grant_zoom_user_license: ' . ($response->message ?? 'unknown error') . ' for user ' . $userid);
            return false;
        }
        return true;
    }

    /** Minimum hours since last login to allow revoke. */
    const ZOOM_REVOKE_LAST_LOGIN_HOURS = 6;

    /**
     * Run revoke-inactive-license: find licensed Zoom users who meet all 3 conditions and set them to Basic.
     * Conditions: (1) last login >= 6h ago, (2) not in a live meeting, (3) no meeting in next 2 hours.
     *
     * @return array [ 'revoked' => int, 'skipped' => int, 'error' => string|null ]
     */
    public function run_revoke_inactive_zoom_licenses() {
        $result = ['revoked' => 0, 'skipped' => 0, 'error' => null];
        if ($this->config->platform != $this::PLATFORM_ZOOM || empty($this->config->zoom_revoke_inactive_license)) {
            return $result;
        }

        // Exclude users that belong to selected Zoom groups.
        $excludedusers = [];
        $excludedcsv = (string) ($this->config->zoom_revoke_excluded_groupids ?? '');
        $excludedgroupids = $excludedcsv !== '' ? array_filter(array_map('trim', explode(',', $excludedcsv))) : [];
        if (!empty($excludedgroupids)) {
            foreach ($excludedgroupids as $gid) {
                $members = $this->get_zoom_group_member_user_ids($gid);
                if ($members === null) {
                    $result['error'] = 'Could not fetch Zoom group members for exclusions; skipping revoke run.';
                    return $result;
                }
                foreach ($members as $uid) {
                    $excludedusers[(string) $uid] = true;
                }
            }
        }

        $sixhoursago = time() - (self::ZOOM_REVOKE_LAST_LOGIN_HOURS * 3600);
        $usersinmeeting = $this->get_zoom_live_meeting_participant_user_ids();
        if ($usersinmeeting === null) {
            $result['error'] = 'Could not fetch live meeting participants; skipping revoke run.';
            return $result;
        }
        $usersinmeeting = array_flip($usersinmeeting);
        $nexttoken = '';
        do {
            $url = 'users?page_size=300&status=active';
            if ($nexttoken !== '') {
                $url .= '&next_page_token=' . urlencode($nexttoken);
            }
            $response = $this->call_zoom_api($url, [], 'get', false, true);
            if (empty($response->users) && empty($response->total_records)) {
                if (!empty($response->message)) {
                    $result['error'] = $response->message;
                }
                break;
            }
            foreach ($response->users as $user) {
                if (isset($user->type) && (int) $user->type !== 2) {
                    continue;
                }
                $uid = $user->id;
                if (!empty($excludedusers) && isset($excludedusers[(string) $uid])) {
                    $result['skipped']++;
                    continue;
                }
                if (isset($usersinmeeting[$uid])) {
                    $result['skipped']++;
                    continue;
                }
                $detail = $this->get_zoom_user($uid);
                if (!$detail) {
                    $result['skipped']++;
                    continue;
                }
                $lastlogin = null;
                if (!empty($detail->last_login_time)) {
                    $lastlogin = strtotime($detail->last_login_time);
                }
                if ($lastlogin !== null && $lastlogin > $sixhoursago) {
                    $result['skipped']++;
                    continue;
                }
                $scheduled = $this->get_zoom_user_scheduled_meetings_next_hours($uid, 2);
                if (!empty($scheduled)) {
                    $result['skipped']++;
                    continue;
                }
                if ($this->revoke_zoom_user_license($uid)) {
                    $result['revoked']++;
                    mtrace('Revoked Zoom license for user: ' . ($detail->email ?? $uid));
                } else {
                    $result['skipped']++;
                }
            }
            $nexttoken = isset($response->next_page_token) ? $response->next_page_token : '';
        } while ($nexttoken !== '');

        return $result;
    }

    /**
     * Call the Webex API.
     *
     * This method sends a request to the Webex API and returns the response.
     *
     * @param string $url The API endpoint.
     * @param array $jsondata The data to send in JSON format (default is an empty array).
     * @param string $method The HTTP method to use (default is 'get').
     * @param bool $getinfo Whether to retrieve cURL request information (default is false).
     * @return object|array|null The response from the Webex API, or null if an error occurs.
     *
     * @throws \Exception If the cURL request fails.
     */
    public function call_webex_api($url, $jsondata = [], $method = 'get', $getinfo = false) {

        static $jwt;
        if (!isset($jwt)) {
            $jwt = $this->get_webex_token();
        }

        $options = [
                'RETURNTRANSFER' => true,
                'CURLOPT_MAXREDIRS' => 10,
                'CURLOPT_TIMEOUT' => 30,
        ];

        $header = [
                'authorization: Bearer ' . $jwt,
                'Content-Type: application/json',
        ];

        $curl = new \curl();
        $curl->setHeader($header);
        $jsonresult = $curl->$method('https://webexapis.com/v1/' . $url, $jsondata, $options);

        $headerresponse = $curl->getResponse();
        if (preg_match('/<([^>]+)>/', $headerresponse['link'], $matches)) {
            $response = json_decode($jsonresult);
            $response->next_page = $matches[1];
        } else {
            $response = json_decode($jsonresult);
        }

        if ($response->message) {
            mtrace('Error: ' . $response->message);
        }

        if ($getinfo) {
            return $curl->get_info();
        }

        return $response;
    }

    /**
     * Makes a request to the Unicko API.
     *
     * @param string $path The API endpoint path.
     * @param array $jsondata The data to send in the request (default empty array).
     * @param string $method The HTTP method to use (default 'get').
     * @param bool $getinfo Whether to return cURL info (default false).
     * @return mixed The API response or cURL info, depending on $getinfo.
     */
    public function call_unicko_api($path, $jsondata = [], $method = 'get', $getinfo = false) {

        $options = [
                'RETURNTRANSFER' => true,
                'CURLOPT_MAXREDIRS' => 10,
                'CURLOPT_TIMEOUT' => 30,
        ];

        $header = [
                'authorization: Basic ' . base64_encode($this->config->unickokey . ':' . $this->config->unickosecret),
                'Content-Type: application/json',
        ];

        $curl = new \curl();
        $curl->setHeader($header);
        $jsonresult = $curl->$method('https://api.unicko.com/v1/' . $path, $jsondata, $options);

        $headerresponse = $curl->getResponse();
        if (preg_match('/<([^>]+)>/', $headerresponse['link'], $matches)) {
            $response = json_decode($jsonresult);
            $response->next_page = $matches[1];
        } else {
            $response = json_decode($jsonresult);
        }

        if ($response->message) {
            mtrace('Error: ' . $response->message);
        }

        if ($getinfo) {
            return $curl->get_info();
        }

        return $response;
    }

    /**
     * Fetch meetings data.
     *
     * @param stdClass $data The data object.
     * @param array $tmp Temporary array to accumulate meetings from each page (used in recursive calls).
     * @return array|null The meetings data if successful, otherwise null.
     */
    public function fetch_meetings($data, $tmp = []) {

        // Construct the URL with the next_page_token if it exists.
        $url = "/metrics/meetings/?page_size=300&type={$data->type}&from={$data->from}&to={$data->to}";
        if (!empty($data->next_page_token)) {
            $url .= "&next_page_token={$data->next_page_token}";
        }

        $object = $this->call_zoom_api($url);
        if ($this->remember_zoom_scope_error($object)) {
            return null;
        }

        // Merge the current page of meetings into the accumulated list.
        if (isset($object->meetings)) {
            $tmp = array_merge($tmp, $object->meetings);
        }

        // Check if there's a next page, and recursively fetch it if so.
        if (!empty($object->next_page_token)) {
            $data->next_page_token = $object->next_page_token;
            return $this->fetch_meetings($data, $tmp);
        }

        // Return all accumulated meetings once pagination is complete.
        return !empty($tmp) ? $tmp : null;
    }

    /**
     * Remove the passcode from a Zoom cloud recording so the file can be downloaded without it.
     *
     * @param object $meeting Metrics meeting with uuid or id.
     * @return bool
     */
    public function clear_zoom_recording_passcode($meeting): bool {
        $result = $this->unlock_zoom_recording_permissions($meeting);
        foreach ($result['lines'] as $line) {
            mtrace('Task: ' . $line);
        }
        return $result['unlocked'];
    }

    /**
     * Open a Zoom recording and store a download URL that is not blocked.
     *
     * Recovery already clears the passcode, sign-in requirement, and download
     * lock. The regular upload uses the same steps so a queued file can be
     * fetched without a separate recover action.
     *
     * @param stdClass $record local_stream_rec row, updated in place
     * @return stdClass
     */
    public function prepare_zoom_recording_download(stdClass $record): stdClass {
        if ((int) $this->config->platform !== self::PLATFORM_ZOOM) {
            return $record;
        }

        $zoommeeting = $this->zoom_meeting_from_record($record);
        $unlock = $this->unlock_zoom_recording_permissions($zoommeeting);
        foreach ($unlock['lines'] as $line) {
            mtrace('Task: ' . $line);
        }
        $refreshed = $this->refresh_zoom_recording_download($record, $zoommeeting, $unlock['unlocked']);
        foreach ($refreshed['lines'] as $line) {
            mtrace('Task: ' . $line);
        }
        return $record;
    }

    /**
     * Zoom meeting identifiers that can be used in a recordings API path.
     *
     * @param object $meeting
     * @return string[]
     */
    private function zoom_recording_targets($meeting): array {
        $targets = [];
        $uuid = trim((string) ($meeting->uuid ?? ''));
        if ($uuid !== '') {
            $targets[] = $this->encode_uuid($uuid);
            if (strpbrk($uuid, '=+/') !== false) {
                $targets[] = rawurlencode($uuid);
            }
        }
        $meetingid = trim((string) ($meeting->id ?? ''));
        if ($meetingid !== '') {
            $targets[] = rawurlencode($meetingid);
        }
        return array_values(array_unique($targets));
    }

    /**
     * Open a recovered Zoom recording so the file can be downloaded.
     *
     * Clears the passcode, turns off viewer authentication, allows download,
     * and shares the recording publicly. Each setting is sent on its own so one
     * rejected field does not keep the others locked.
     *
     * @param object $meeting Meeting with uuid and/or id
     * @return array{unlocked: bool, lines: string[]}
     */
    private function unlock_zoom_recording_permissions($meeting): array {
        $targets = $this->zoom_recording_targets($meeting);
        if (!$targets) {
            return ['unlocked' => false, 'lines' => ['Recording permissions: missing Zoom meeting id']];
        }

        $payloads = [
                'access' => [
                        'password' => '',
                        'viewer_download' => true,
                        'recording_authentication' => false,
                ],
                'share' => [
                        'share_recording' => 'publicly',
                ],
                'registration' => [
                        'on_demand' => false,
                        'approval_type' => 2,
                ],
        ];

        $lines = [];
        $opened = [];
        foreach ($targets as $target) {
            foreach ($payloads as $name => $payload) {
                if (!empty($opened[$name])) {
                    continue;
                }
                $url = 'meetings/' . $target . '/recordings/settings';
                $result = $this->call_zoom_api($url, $payload, 'patch', false, true, true);
                $code = (is_array($result) && isset($result['info']['http_code'])) ? (int) $result['info']['http_code'] : 0;
                $message = '';
                if (is_array($result) && is_object($result['response'] ?? null) && !empty($result['response']->message)) {
                    $message = (string) $result['response']->message;
                }
                $line = 'PATCH ' . $url . ' ' . $name . ' -> HTTP ' . $code;
                if ($message !== '') {
                    $line .= ' ' . $message;
                }
                $lines[] = $line;
                if ($code === 204) {
                    $opened[$name] = true;
                }
            }
            if (count($opened) === count($payloads)) {
                break;
            }
        }

        return [
                'unlocked' => !empty($opened['access']) && !empty($opened['share']),
                'lines' => $lines,
        ];
    }

    /**
     * Read the Zoom recording again and store a download URL that is not blocked.
     *
     * @param stdClass $record local_stream_rec row, updated in place
     * @param object $meeting Zoom meeting with uuid and/or id
     * @param bool $unlocked True when public sharing and download were opened
     * @return array{lines: string[], files: array}
     */
    private function refresh_zoom_recording_download(stdClass $record, $meeting, bool $unlocked): array {
        global $DB;

        $lines = [];
        $files = [];
        $response = null;
        $code = 0;
        $updated = false;
        foreach ($this->zoom_recording_targets($meeting) as $target) {
            $url = 'meetings/' . $target . '/recordings?include_fields=download_access_token&ttl=604800';
            $result = $this->call_zoom_api($url, [], 'get', false, true, true);
            $code = (is_array($result) && isset($result['info']['http_code'])) ? (int) $result['info']['http_code'] : 0;
            $response = (is_array($result) && is_object($result['response'] ?? null)) ? $result['response'] : null;
            $files = ($response && isset($response->recording_files) && is_array($response->recording_files))
                    ? $response->recording_files
                    : [];
            $message = ($response && !empty($response->message)) ? (string) $response->message : '';
            $line = 'GET meetings/' . $target . '/recordings -> HTTP ' . $code . ' files=' . count($files);
            if ($message !== '') {
                $line .= ' ' . $message;
            }
            $lines[] = $line;
            if ($code === 200 && $files) {
                break;
            }
        }

        $wanted = (string) ($record->recordingid ?? '');
        $file = null;
        foreach ($files as $candidate) {
            if (!is_object($candidate)) {
                continue;
            }
            if ($wanted !== '' && (string) ($candidate->id ?? '') === $wanted) {
                $file = $candidate;
                break;
            }
            if ($file === null && isset($candidate->file_type) && strtolower((string) $candidate->file_type) === 'mp4') {
                $file = $candidate;
            }
        }
        if ($file && !empty($file->download_url)) {
            $url = (string) $file->download_url;
            $passcode = '';
            if ($response) {
                $passcode = (string) ($response->recording_play_passcode ?? $response->password ?? '');
            }
            if ($passcode !== '' && strpos($url, 'pwd=') === false) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . 'pwd=' . rawurlencode($passcode);
            }
            $token = ($response && !empty($response->download_access_token))
                    ? (string) $response->download_access_token
                    : '';
            // A stored Zoom CDN link expires on its own. A fresh API token is what makes the file download.
            if ($token !== '' && strpos($url, 'access_token=') === false) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . 'access_token=' . rawurlencode($token);
            }
            $data = json_decode((string) ($record->recordingdata ?? ''));
            if (!is_object($data)) {
                $data = new stdClass();
            }
            $data->download_url = $url;
            if (!empty($file->play_url)) {
                $data->play_url = (string) $file->play_url;
            }
            $record->recordingdata = json_encode($data);
            if (!empty($record->id)) {
                $update = new stdClass();
                $update->id = $record->id;
                $update->recordingdata = $record->recordingdata;
                $DB->update_record('local_stream_rec', $update);
            }
            $lines[] = 'Download URL updated';
            $updated = true;
        }

        return ['lines' => $lines, 'files' => $files, 'updated' => $updated];
    }

    /**
     * Active cloud recording files for one Zoom meeting instance.
     *
     * @param object $meeting Metrics meeting (needs uuid)
     * @return array
     */
    public function zoom_recording_files($meeting): array {
        if (empty($meeting->uuid)) {
            return [];
        }
        $response = $this->call_zoom_api('meetings/' . $this->encode_uuid($meeting->uuid) . '/recordings', [], 'get', false, true);
        $files = (is_object($response) && isset($response->recording_files) && is_array($response->recording_files))
                ? $response->recording_files
                : [];
        return $files;
    }

    /**
     * Recording files currently in the Zoom trash for this meeting instance.
     *
     * @param object $meeting
     * @param string $from Y-m-d
     * @param string $to Y-m-d
     * @param string $recordingid Optional Zoom recording file id to match inside the trash
     * @return array Trash meeting objects that belong to this meeting id, uuid, or file
     */
    public function zoom_trash_files_for_meeting($meeting, string $from, string $to, string $recordingid = ''): array {
        $email = strtolower(trim((string) ($meeting->email ?? '')));
        if ($email === '' || $from === '' || $to === '') {
            return [];
        }

        $meetings = [];
        $token = '';
        for ($page = 0; $page < 5; $page++) {
            $url = 'users/' . rawurlencode($email) . '/recordings?trash=true'
                    . '&from=' . rawurlencode($from)
                    . '&to=' . rawurlencode($to)
                    . '&page_size=300';
            if ($token !== '') {
                $url .= '&next_page_token=' . rawurlencode($token);
            }
            $response = $this->call_zoom_api($url, [], 'get', false, true);
            if (!is_object($response)) {
                break;
            }
            if (!empty($response->meetings) && is_array($response->meetings)) {
                $meetings = array_merge($meetings, $response->meetings);
            }
            $token = trim((string) ($response->next_page_token ?? ''));
            if ($token === '') {
                break;
            }
        }

        $wantedid = (string) ($meeting->id ?? '');
        $wanteduuid = (string) ($meeting->uuid ?? '');
        $matched = [];
        foreach ($meetings as $trashed) {
            if (!is_object($trashed)) {
                continue;
            }
            $sameid = $wantedid !== '' && (string) ($trashed->id ?? '') === $wantedid;
            $sameuuid = $wanteduuid !== '' && (string) ($trashed->uuid ?? '') === $wanteduuid;
            $samefile = false;
            if ($recordingid !== '' && !empty($trashed->recording_files) && is_array($trashed->recording_files)) {
                foreach ($trashed->recording_files as $file) {
                    if (is_object($file) && (string) ($file->id ?? '') === $recordingid) {
                        $samefile = true;
                        break;
                    }
                }
            }
            if (!$sameuuid && !$sameid && !$samefile) {
                continue;
            }
            $matched[] = $trashed;
        }
        return $matched;
    }

    /**
     * Restore trashed Zoom recording files for the matched trash meetings.
     *
     * @param object $meeting Metrics meeting, used as a fallback id
     * @param array $trashmeetings Meetings returned by the Zoom trash list
     * @return array{success: bool, lines: string[]}
     */
    public function recover_zoom_trash_files($meeting, array $trashmeetings): array {
        $lines = [];
        $success = false;
        foreach ($trashmeetings as $trashed) {
            if (!is_object($trashed)) {
                continue;
            }
            $uuid = (string) ($trashed->uuid ?? $meeting->uuid ?? '');
            $meetingid = (string) ($trashed->id ?? $meeting->id ?? '');
            $base = $uuid !== '' ? ('meetings/' . $this->encode_uuid($uuid)) : ('meetings/' . rawurlencode($meetingid));
            $files = (isset($trashed->recording_files) && is_array($trashed->recording_files))
                    ? $trashed->recording_files
                    : [];
            foreach ($files as $file) {
                $recordingid = is_object($file) ? (string) ($file->id ?? '') : '';
                if ($recordingid === '') {
                    continue;
                }
                $url = $base . '/recordings/' . rawurlencode($recordingid) . '/status';
                $attempt = $this->zoom_recover_status($url);
                $lines[] = $attempt['line'];
                mtrace('Task: Recover trash file #' . $recordingid . ' HTTP ' . $attempt['code']);
                if ($attempt['code'] === 204) {
                    $success = true;
                }
            }
            if ($base !== '') {
                $attempt = $this->zoom_recover_status($base . '/recordings/status');
                $lines[] = $attempt['line'];
                mtrace('Task: Recover trash meeting recordings HTTP ' . $attempt['code']);
                if ($attempt['code'] === 204) {
                    $success = true;
                }
            }
        }
        return ['success' => $success, 'lines' => $lines];
    }

    /**
     * Index recordings based on data.
     *
     * @param stdClass $data The data object.
     * @return void
     */
    public function listing_zoom($data) {
        global $DB;

        $this->zoomscopemissing = [];
        $meetings = $this->fetch_meetings($data);
        if (!$meetings) {
            if ($this->zoomscopemissing) {
                mtrace(get_string('zoommissingscopes', 'local_stream', implode(', ', $this->zoomscopemissing)));
            } else {
                mtrace('Task: No Zoom meetings were found.');
            }
            return;
        }

        $fetched = count($meetings);
        $meetings = $this->filter_meetings_for_sync($meetings);
        $totalcount = count($meetings);
        if ($totalcount !== $fetched) {
            mtrace('Task: Found ' . $fetched . ' meetings; ' . $totalcount . ' match the sync filter.');
        } else {
            mtrace('Task: Found ' . $totalcount . ' meetings');
        }
        if (!$meetings) {
            mtrace('Task: No meetings left after filter.');
            return;
        }

        $i = 0;
        foreach ($meetings as $meeting) {

            $meetingdetails = $this->format_meeting_log_details($meeting);
            mtrace('Task: Checking meeting ' . $i . ' out of ' . $totalcount . ' #' . $meeting->id . $meetingdetails);
            $i++;

            if ($this->clearrecordingpasscode) {
                $this->clear_zoom_recording_passcode($meeting);
            }

            $files = $this->zoom_recording_files($meeting);
            if (!$files && $this->recoverzoomtrash) {
                mtrace('Task: No active Zoom recording. Checking the Zoom trash.');
                $trashed = $this->zoom_trash_files_for_meeting($meeting, (string) $data->from, (string) $data->to);
                if (!$trashed) {
                    mtrace('Task: No recordings in the Zoom trash for this meeting.');
                } else {
                    $trashfilecount = 0;
                    foreach ($trashed as $trashedmeeting) {
                        if (is_object($trashedmeeting) && !empty($trashedmeeting->recording_files)) {
                            $trashfilecount += count($trashedmeeting->recording_files);
                        }
                    }
                    mtrace('Task: Found ' . $trashfilecount . ' file(s) in the Zoom trash. Recovering.');
                    $this->recover_zoom_trash_files($meeting, $trashed);
                    $files = $this->zoom_recording_files($meeting);
                    if ($files) {
                        mtrace('Task: Recovered ' . count($files) . ' recording file(s) from the Zoom trash.');
                    } else {
                        mtrace('Task: Zoom trash recover did not return active recording files.');
                    }
                }
            }

            if (!$files) {
                if (empty($meeting->has_recording)) {
                    mtrace('Task: No Zoom recording for this meeting.');
                } else {
                    mtrace('Task: Zoom marked a recording, but no recording files were returned.');
                }
                continue;
            }

            $mp4count = 0;
            foreach ($files as $file) {
                if (isset($file->file_type) && strtolower($file->file_type) === 'mp4') {
                    $mp4count++;
                }
            }
            mtrace('Task: Zoom recordings found: ' . count($files) . ' file(s), ' . $mp4count . ' mp4.');

            foreach ($files as $recording) {

                if ($exists = $DB->get_record('local_stream_rec',
                        ['meetingid' => $meeting->id, 'recordingid' => $recording->id])) {

                    if ($this->resetexistingstatus) {
                        $this->reset_recording_to_initial_status($exists, [
                                'meetingdata' => json_encode($meeting),
                                'recordingdata' => json_encode($recording),
                                'topic' => $meeting->topic,
                                'email' => strtolower($meeting->email),
                        ]);
                    } else {
                        mtrace('Task: Skipping recording #' . $recording->id
                                . ' was previously saved and exists in the db.' . $meetingdetails);
                    }
                    continue;
                }

                // Closed caption.
                if (strtolower($recording->file_type) == 'cc' || strtolower($recording->file_type) == 'transcript') {
                    if ($existcc = $DB->get_record('local_stream_cc',
                            ['meetingid' => $meeting->id, 'uuid' => $meeting->uuid])) {

                        mtrace('Task: Skipping closed caption recording #' . $recording->id .
                                ' was previously saved and exists in the db.' . $meetingdetails);
                        continue;
                    } else {
                        $newcc = new stdClass();
                        $newcc->meetingid = $meeting->id;
                        $newcc->uuid = $meeting->uuid;
                        $newcc->downloadurl = $recording->download_url;
                        $newcc->timecreated = time();
                        $DB->insert_record('local_stream_cc', $newcc);

                        mtrace('Task: A new closed caption (CC) was found and saved in the database.' . $meetingdetails);
                    }
                }

                if (strtolower($recording->file_type) != 'mp4') {
                    continue;
                }

                mtrace('Task: A new recording was found and saved in the database.' . $meetingdetails);

                $newrecording = new stdClass();
                $newrecording->topic = $meeting->topic;
                $newrecording->email = strtolower($meeting->email);
                $newrecording->dept = $meeting->dept;
                $newrecording->starttime = $meeting->start_time;
                $newrecording->endtime = $meeting->end_time;
                $newrecording->duration = $meeting->duration;
                $newrecording->participants = $meeting->participants;
                $newrecording->meetingid = $meeting->id;
                $newrecording->recordingid = $recording->id;
                $newrecording->meetingdata = json_encode($meeting);
                $newrecording->recordingdata = json_encode($recording);
                $newrecording->timecreated = time();
                $newrecording->visible = $this->recording_visible_for_host($newrecording->email ?? '');

                // Publish immediately.
                if ($this->config->storage == $this::STORAGE_NODOWNLOAD) {
                    $newrecording->status = $this::MEETING_STATUS_READY;
                }

                $DB->insert_record('local_stream_rec', $newrecording);
            }
        }
    }

    /**
     * Index recordings based on data for WEBEX.
     *
     * @param stdClass $data The data object.
     * @return void
     */
    public function listing_webex($data) {

        global $DB;

        $meetings = $this->call_webex_api('admin/recordings?' . http_build_query($data, '?', '&'), null, 'get');

        mtrace('Welcome JWT: ' . $this->config->webexjwt);
        if (!$meetings->items) {
            mtrace('Task: No Webex meetings were found.');
            return;
        }

        $fetched = count($meetings->items);
        $meetings->items = $this->filter_meetings_for_sync($meetings->items);
        $totalcount = count($meetings->items);
        if ($totalcount !== $fetched) {
            mtrace('Task: Found ' . $fetched . ' meetings; ' . $totalcount . ' match the sync filter.');
        } else {
            mtrace('Task: Found ' . $totalcount . ' meetings');
        }
        if (!$meetings->items) {
            mtrace('Task: No meetings left after filter.');
            return;
        }

        $i = 0;
        foreach ($meetings->items as $meeting) {

            $meetingdetails = $this->format_meeting_log_details($meeting);
            mtrace('Task: Checking meeting ' . $i . ' out of ' . $totalcount . ' #' . $meeting->id . $meetingdetails);
            $i++;

            $recording = $this->call_webex_api('recordings/' . $meeting->id . '?hostEmail=' . $meeting->hostEmail, null, 'get');
            if (!$recording->temporaryDirectDownloadLinks) {
                continue;
            }

            // Special adjustments for webex.
            $recording->file_size = $recording->sizeBytes;
            $meeting->explode = explode('_', $meeting->meetingId);
            $meeting->meetingId = end($meeting->explode);

            if ($exists = $DB->get_record('local_stream_rec',
                    ['meetingid' => $meeting->meetingId, 'recordingid' => $meeting->id])) {

                if ($this->resetexistingstatus) {
                    $this->reset_recording_to_initial_status($exists, [
                            'meetingdata' => json_encode($meeting),
                            'recordingdata' => json_encode($recording),
                            'topic' => $meeting->topic,
                            'email' => strtolower($meeting->hostEmail),
                    ]);
                } else {
                    mtrace('Task: Skipping recording #' . $meeting->id
                            . ' was previously saved and exists in the db.' . $meetingdetails);
                }
                continue;
            }

            if (strtolower($meeting->format) != 'mp4') {
                continue;
            }

            mtrace('Task: A new recording was found and saved in the database.' . $meetingdetails);

            $newrecording = new stdClass();
            $newrecording->topic = $meeting->topic;
            $newrecording->email = strtolower($meeting->hostEmail);
            $newrecording->dept = $meeting->serviceType;
            $newrecording->starttime = $meeting->createTime;
            $newrecording->endtime = $meeting->timeRecorded;
            $newrecording->duration = $this->seconds_to_hms($meeting->durationSeconds);
            $newrecording->participants = 0;
            $newrecording->meetingid = $meeting->meetingId;
            $newrecording->recordingid = $meeting->id;
            $newrecording->meetingdata = json_encode($meeting);
            $newrecording->recordingdata = json_encode($recording);
            $newrecording->timecreated = time();
            $newrecording->visible = $this->recording_visible_for_host($newrecording->email ?? '');

            // Publish immediately.
            if ($this->config->storage == $this::STORAGE_NODOWNLOAD) {
                $newrecording->status = $this::MEETING_STATUS_READY;
            }

            $DB->insert_record('local_stream_rec', $newrecording);
        }

        // Next page.
        if ($meetings->next_page) {
            $parsed = parse_url($meetings->next_page);
            parse_str($parsed['query'], $data);
            $data = (object) $data;
            return $this->listing_webex($data);
        }
    }

    /**
     * Index recordings based on data for UNICKO.
     *
     * @param stdClass $data The data object.
     * @return void
     */
    public function listing_unicko($data) {

        global $DB;

        $meetings = $this->call_unicko_api('recordings?' . http_build_query($data, '?', '&'), null, 'get');
        if (!$meetings->items) {
            mtrace('Task: No Webex meetings were found.');
            return;
        } else {
            $totalcount = count($meetings->items);
            mtrace('Task: Found ' . $totalcount . ' meetings');
        }

        // Get the current time and the time for $data->days days ago.
        $currenttime = time();
        $daysago = strtotime('-' . ($data->days + 1) . ' days', $currenttime);
        $stop = false;

        $i = 0;
        foreach ($meetings->items as $meeting) {

            // Get the timestamp for the end time of the meeting.
            $meetingendtime = strtotime($meeting->end_time);
            $stop = ($meetingendtime < $daysago ? true : false);

            if ($stop) {
                continue;
            }

            mtrace('Task: Checking meeting ' . $i . ' out of ' . $totalcount . ' #' . $meeting->id);

            $details = $this->call_unicko_api('meetings/' . $meeting->meeting, null, 'get');
            if (isset($details) && isset($details->ext_id)) {
                $meeting->instanceid = $details->ext_id;
            }

            $i++;
            if ($exists = $DB->get_record('local_stream_rec',
                    ['meetingid' => $meeting->meeting, 'recordingid' => $meeting->id])) {

                if ($this->resetexistingstatus) {
                    $this->reset_recording_to_initial_status($exists, [
                            'starttime' => $meeting->start_time,
                            'endtime' => $meeting->end_time,
                            'meetingdata' => json_encode($meeting),
                            'recordingdata' => json_encode($meeting),
                    ]);
                } else {
                    $exists->starttime = $meeting->start_time;
                    $exists->endtime = $meeting->end_time;
                    $exists->meetingdata = json_encode($meeting);
                    $exists->recordingdata = json_encode($meeting);

                    $DB->update_record('local_stream_rec', $exists);
                    mtrace('Task: Updating recording #' . $meeting->id . ' details in the db.');
                }

                continue;
            }

            mtrace('Task: A new recording was found and saved in the database.');

            $newrecording = new stdClass();
            $newrecording->topic = $details->name;
            $newrecording->starttime = $meeting->start_time;
            $newrecording->endtime = $meeting->end_time;
            $newrecording->meetingid = $meeting->meeting;
            $newrecording->recordingid = $meeting->id;
            $newrecording->meetingdata = json_encode($meeting);
            $newrecording->recordingdata = json_encode($meeting);
            $newrecording->timecreated = time();

            $module = $DB->get_record('modules', ['name' => 'lti']);
            if ($module && isset($meeting->instanceid)) {
                $cm = $DB->get_record('course_modules',
                        ['instance' => $meeting->instanceid, 'module' => $module->id]);

                if ($cm && isset($cm->course)) {
                    // Get the context of the course.
                    $context = context_course::instance($cm->course);
                    $teachers = get_role_users(3, $context); // 3 is the default role ID for teachers.

                    if (!empty($teachers)) {
                        foreach ($teachers as $teacher) {
                            $newrecording->email = $teacher->email; // Return the first teacher's user ID.
                        }
                    }
                }
            }

            $newrecording->visible = $this->recording_visible_for_host($newrecording->email ?? '');

            // Publish immediately.
            if ($this->config->storage == $this::STORAGE_NODOWNLOAD) {
                $newrecording->status = $this::MEETING_STATUS_READY;
            }

            $DB->insert_record('local_stream_rec', $newrecording);
        }

        // Next page.
        if (isset($meetings->paging) && !$stop) {
            $parsed = parse_url($meetings->paging->next);
            parse_str($parsed['query'], $data);
            $data = (object) $data;

            return $this->listing_unicko($data);
        }
    }

    /**
     * Updates the recording information.
     *
     * @param int $id The ID of the recording to be updated.
     * @param bool|null $visible Whether the recording is visible or not (null if not to be updated).
     * @param int|bool $status The status of the meeting (false if not to be updated).
     *
     * @return bool True if the update is successful, false otherwise.
     * @throws coding_exception When there's an issue during the update process.
     */
    public function update_recording($id, $visible, $status = false) {
        global $DB;

        $task = new \local_stream\task\notifications();
        $meeting = $DB->get_record('local_stream_rec',
                ['id' => $id]);

        $cm = get_coursemodule_from_instance('stream', $meeting->moduleid);

        if ($meeting) {
            if ($status) {
                $meeting->status = $status;

                if ($status == $this::MEETING_STATUS_DELETED) {
                    $source = $DB->get_record('course_modules',
                            ['course' => $meeting->course, 'instance' => $meeting->moduleid]);
                    delete_mod_from_section($source->id, $source->section);
                    if ($cm) {
                        course_modinfo::purge_course_module_cache($meeting->course, $cm->id);
                    }
                }
            }

            if ($visible !== null) {
                $meeting->visible = $visible;
            }

            $DB->update_record('local_stream_rec', $meeting);
            if ($cm) {
                if ($visible !== null) {
                    $cm->visible = $visible;
                }

                if ($task && $cm->visible && $meeting->course) {
                    $coursecontext = \context_course::instance($meeting->course);
                    $users = get_enrolled_users($coursecontext);
                    foreach ($users as $user) {
                        $task->set_custom_data([
                                'userid' => $user->id,
                                'courseid' => $meeting->course,
                                'meetingid' => $meeting->id,
                                'date' => userdate(strtotime($meeting->starttime), '%d/%m/%Y'),
                                'time' => userdate(strtotime($meeting->starttime), '%H:%M'),
                                'topic' => $meeting->topic]);
                        \core\task\manager::queue_adhoc_task($task);
                    }
                }

                $cm->timemodified = time();
                $DB->update_record('course_modules', $cm);
                course_modinfo::purge_course_module_cache($meeting->course, $cm->id);
            }

            return true;
        }

        return false;
    }

    /**
     * Recovers a recording for a Zoom meeting.
     *
     * This function attempts to recover a recording associated with a specific meeting
     * by making a call to the Zoom API. The meeting and recording information are retrieved
     * from the 'local_stream_rec' table using the provided $id.
     *
     * @param int $id The ID of the recording to be recovered.
     * @return bool True if the recording was successfully recovered, false otherwise.
     */
    public function recover_recording($id) {
        global $DB;

        $meeting = $DB->get_record('local_stream_rec', ['id' => $id]);
        if (!$meeting) {
            return false;
        }

        if (!isset($meeting->meetingdata)) {
            return false;
        }

        if ($this->config->platform == $this::PLATFORM_ZOOM) {
            $result = $this->recover_zoom_stored_recording($meeting);
            if ($result['success']) {
                $result['detail'] .= "\n" . $this->recording_log_download_detail($meeting);
            } else {
                $result['detail'] .= "\n" . 'Zoom did not return a recording file. The previous download link has expired.';
            }
            $this->log_recording_action((int) $meeting->id, 'recover', $result['success'], $result['message'], $result['detail']);
            if ($result['success']) {
                $this->requeue_recovered_recording($meeting);
            }
            return $result['success'];
        }

        $recover = null;
        if ($this->config->platform == $this::PLATFORM_WEBEX) {
            $recover =
                    $this->call_webex_api('recordings/' . $meeting->recordingid . '?hostEmail=' . $meeting->email, null, 'get');
            if (isset($recover->temporaryDirectDownloadLinks)) {
                $meeting->recordingdata = json_encode($recover);
                $recover = [
                        'http_code' => 204,
                ];
            } else {
                $recover = [
                        'http_code' => 404,
                ];
            }

        } else if ($this->config->platform == $this::PLATFORM_UNICKO) {
            $recover = $this->call_unicko_api('meetings/' . $meeting->meeting, null, 'get');
            if (isset($recover) && isset($recover->ext_id)) {
                $meeting->instanceid = $recover->ext_id;
            }

            $meeting->meetingdata = json_encode($meeting);
            $meeting->recordingdata = json_encode($meeting);
        }

        if (is_array($recover)) {
            $ok = (int) ($recover['http_code'] ?? 0) === 204;
            $detail = 'HTTP ' . ($recover['http_code'] ?? 0);
        } else if (is_object($recover)) {
            $ok = true;
            $detail = 'response received';
        } else {
            $ok = false;
            $detail = '';
        }
        $this->log_recording_action(
                (int) $meeting->id,
                'recover',
                $ok,
                $ok
                        ? get_string('recordingcycle', 'local_stream', $meeting->id)
                        : get_string('error', 'local_stream'),
                trim($detail . "\n" . $this->recording_log_download_detail($meeting))
        );
        if ($ok) {
            $save = new stdClass();
            $save->id = $meeting->id;
            $save->recordingdata = $meeting->recordingdata;
            $save->meetingdata = $meeting->meetingdata;
            $DB->update_record('local_stream_rec', $save);
            $this->requeue_recovered_recording($meeting);
        }
        return $ok;
    }

    /**
     * Restore one stored Zoom recording, including a copy that only remains in the Zoom trash.
     *
     * @param stdClass $record local_stream_rec row
     * @return array{success: bool, message: string, detail: string}
     */
    private function recover_zoom_stored_recording(stdClass $record): array {
        $lines = [];
        $zoommeeting = $this->zoom_meeting_from_record($record);
        $recordingid = (string) ($record->recordingid ?? '');
        $uuid = (string) ($zoommeeting->uuid ?? '');
        $meetingid = (string) ($zoommeeting->id ?? $record->meetingid ?? '');

        $bases = [];
        if ($uuid !== '') {
            $bases[] = 'meetings/' . $this->encode_uuid($uuid);
        }
        if ($meetingid !== '') {
            $bases[] = 'meetings/' . rawurlencode($meetingid);
        }

        foreach (array_unique($bases) as $base) {
            $urls = [];
            if ($recordingid !== '') {
                $urls[] = $base . '/recordings/' . rawurlencode($recordingid) . '/status';
            }
            $urls[] = $base . '/recordings/status';
            foreach ($urls as $url) {
                $attempt = $this->zoom_recover_status($url);
                $lines[] = $attempt['line'];
            }
        }

        $unlock = $this->unlock_zoom_recording_permissions($zoommeeting);
        foreach ($unlock['lines'] as $line) {
            $lines[] = $line;
        }
        $refreshed = $this->refresh_zoom_recording_download($record, $zoommeeting, $unlock['unlocked']);
        foreach ($refreshed['lines'] as $line) {
            $lines[] = $line;
        }

        if (empty($refreshed['updated'])) {
            $trashed = [];
            foreach ($this->zoom_trash_windows($record) as $window) {
                [$from, $to] = $window;
                $lines[] = 'Trash search ' . ($zoommeeting->email ?? '') . ' ' . $from . ' .. ' . $to;
                $found = $this->zoom_trash_files_for_meeting($zoommeeting, $from, $to, $recordingid);
                $lines[] = 'Trash meetings matched: ' . count($found);
                if ($found) {
                    $trashed = $found;
                    break;
                }
            }
            if ($trashed) {
                $trashmeeting = $trashed[0];
                if (!empty($trashmeeting->uuid)) {
                    $zoommeeting->uuid = $trashmeeting->uuid;
                }
                if (!empty($trashmeeting->id)) {
                    $zoommeeting->id = $trashmeeting->id;
                }
                $trashresult = $this->recover_zoom_trash_files($zoommeeting, $trashed);
                foreach ($trashresult['lines'] as $line) {
                    $lines[] = $line;
                }
                $unlock = $this->unlock_zoom_recording_permissions($zoommeeting);
                foreach ($unlock['lines'] as $line) {
                    $lines[] = $line;
                }
                $refreshed = $this->refresh_zoom_recording_download($record, $zoommeeting, $unlock['unlocked']);
                foreach ($refreshed['lines'] as $line) {
                    $lines[] = $line;
                }
            }
        }

        $active = $refreshed['files'];
        $lines[] = 'Active recording files: ' . count($active);
        $success = !empty($refreshed['updated']);

        return [
                'success' => $success,
                'message' => get_string($success ? 'recoverfromzoom' : 'recoverfromzoomfailed', 'local_stream', $record->id),
                'detail' => implode("\n", $lines),
        ];
    }

    /**
     * PUT a Zoom recording recover action and describe the HTTP result.
     *
     * @param string $url Path under the Zoom API, without the host
     * @return array{code: int, line: string}
     */
    private function zoom_recover_status(string $url): array {
        $result = $this->call_zoom_api($url, ['action' => 'recover'], 'put', false, true, true);
        $code = (is_array($result) && isset($result['info']['http_code'])) ? (int) $result['info']['http_code'] : 0;
        $message = '';
        if (is_array($result) && is_object($result['response'] ?? null) && !empty($result['response']->message)) {
            $message = (string) $result['response']->message;
        }
        $line = 'PUT ' . $url . ' -> HTTP ' . $code;
        if ($message !== '') {
            $line .= ' ' . $message;
        }
        return ['code' => $code, 'line' => $line];
    }

    /**
     * Zoom meeting object stored on a local recording row.
     *
     * @param stdClass $record
     * @return stdClass
     */
    private function zoom_meeting_from_record(stdClass $record): stdClass {
        $meeting = json_decode((string) ($record->meetingdata ?? ''));
        if (!is_object($meeting)) {
            $meeting = new stdClass();
        }
        if (empty($meeting->email) && !empty($record->email)) {
            $meeting->email = $record->email;
        }
        if (empty($meeting->id) && !empty($record->meetingid)) {
            $meeting->id = $record->meetingid;
        }
        return $meeting;
    }

    /**
     * One-month Zoom trash window around the recording start.
     *
     * @param stdClass $record
     * @return array{0: string, 1: string} from, to as Y-m-d
     */
    private function zoom_trash_window(stdClass $record): array {
        $windows = $this->zoom_trash_windows($record);
        return $windows ? $windows[0] : [date('Y-m-d', time() - DAYSECS), date('Y-m-d')];
    }

    /**
     * Date ranges to search in the Zoom trash. Each range stays inside one month.
     *
     * @param stdClass $record
     * @return array<int, array{0: string, 1: string}>
     */
    private function zoom_trash_windows(stdClass $record): array {
        $windows = [];
        $add = function ($ts) use (&$windows) {
            $ts = (int) $ts;
            if ($ts < 1) {
                return;
            }
            $from = date('Y-m-d', $ts - DAYSECS);
            $to = date('Y-m-d', $ts + (28 * DAYSECS));
            $windows[$from . '|' . $to] = [$from, $to];
        };

        $add(strtotime((string) ($record->starttime ?? '')));
        $add((int) ($record->timecreated ?? 0));
        $blob = (string) ($record->recordingdata ?? '') . (string) ($record->meetingdata ?? '');
        if (preg_match('/GMT(\d{4})(\d{2})(\d{2})/', $blob, $match)) {
            $add(strtotime($match[1] . '-' . $match[2] . '-' . $match[3]));
        }
        $add(time() - (20 * DAYSECS));

        return array_values($windows);
    }

    /**
     * Queue a recovered recording for upload again.
     *
     * @param stdClass $meeting local_stream_rec row
     * @return void
     */
    private function requeue_recovered_recording(stdClass $meeting): void {
        global $DB;

        $update = new stdClass();
        $update->id = $meeting->id;
        $update->streamid = 0;
        $update->status = 0;
        $update->embedded = 0;
        $update->tries = 0;
        if (property_exists($meeting, 'zoom_cloud_deleted')) {
            $update->zoom_cloud_deleted = 0;
        }
        $DB->update_record('local_stream_rec', $update);

        if (!empty($meeting->course) && !empty($meeting->moduleid)) {
            $source = $DB->get_record('course_modules',
                    ['course' => $meeting->course, 'instance' => $meeting->moduleid]);
            if ($source && !empty($source->section)) {
                delete_mod_from_section($source->id, $source->section);
            }
        }
    }

    /**
     * Store one recording action so the logs page can show whether it worked.
     *
     * @param int $recid
     * @param string $action
     * @param bool $success
     * @param string $message
     * @param string $detail
     * @return void
     */
    public function log_recording_action(int $recid, string $action, bool $success, string $message, string $detail = ''): void {
        global $DB, $USER;

        if (!$DB->get_manager()->table_exists('local_stream_action_log')) {
            return;
        }

        $log = new stdClass();
        $log->recid = $recid;
        $log->userid = !empty($USER->id) ? (int) $USER->id : 0;
        $log->action = substr($action, 0, 32);
        $log->success = $success ? 1 : 0;
        $log->message = $message;
        $log->detail = $detail;
        $log->timecreated = time();
        try {
            $DB->insert_record('local_stream_action_log', $log);
        } catch (\Throwable $e) {
            debugging('local_stream action log failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Zoom/Webex file URL stored on the recording, when the provider gave one.
     *
     * @param stdClass $record local_stream_rec row
     * @return string
     */
    public function recording_direct_file_url(stdClass $record): string {
        $data = $record->recordingdata ?? null;
        if (is_string($data)) {
            $data = json_decode($data);
        }
        if (!is_object($data)) {
            return '';
        }
        foreach (['download_url', 'downloadUrl'] as $key) {
            if (!empty($data->$key) && is_string($data->$key)) {
                return $data->$key;
            }
        }
        return '';
    }

    /**
     * Links written into an action log: the plugin download and the provider file URL.
     *
     * @param stdClass $record local_stream_rec row
     * @return string
     */
    public function recording_log_download_detail(stdClass $record): string {
        $lines = [
                (new moodle_url('/local/stream/index.php', ['action' => 'download', 'id' => $record->id]))->out(false),
        ];
        $direct = $this->recording_direct_file_url($record);
        if ($direct !== '') {
            $lines[] = $direct;
        }
        return implode("\n", $lines);
    }

    /**
     * Download a recording: Stream API when streamid exists, otherwise legacy play URL.
     *
     * @param int $id The local_stream_rec ID.
     * @return bool False on failure. On Stream success this method exits after streaming the file.
     */
    public function download_recording($id) {
        global $DB;

        $recording = $DB->get_record('local_stream_rec', ['id' => $id]);
        if (!$recording) {
            return false;
        }

        $downloaddetail = $this->recording_log_download_detail($recording);
        if (!empty($recording->streamid)) {
            $this->pendingdownloadlog = [
                    'recid' => (int) $recording->id,
                    'detail' => $downloaddetail,
            ];
            $ok = $this->stream_download_video_file(
                    (int) $recording->streamid,
                    (string) ($recording->topic ?? '')
            );
            $this->pendingdownloadlog = null;
            $this->log_recording_action(
                    (int) $recording->id,
                    'download',
                    false,
                    get_string('downloadloggedfailed', 'local_stream', $recording->id),
                    $downloaddetail
            );
            return $ok;
        }

        $directfile = $this->recording_direct_file_url($recording);
        $downloadurl = $directfile !== '' ? $directfile : $this->get_meeting($recording);
        if ($downloadurl) {
            $this->log_recording_action(
                    (int) $recording->id,
                    'download',
                    true,
                    get_string('downloadlogged', 'local_stream', $recording->id),
                    $downloaddetail . "\n" . $downloadurl
            );
            redirect(new moodle_url($downloadurl));
        }

        $this->log_recording_action(
                (int) $recording->id,
                'download',
                false,
                get_string('downloadloggedfailed', 'local_stream', $recording->id),
                $downloaddetail
        );
        return false;
    }

    /**
     * Proxy-download a Stream video via webservice/api/video-download (Bearer apikey).
     *
     * Streams the binary response to the browser so the API key never leaves the server.
     *
     * @param int $videoid Stream video id
     * @param string $fallbackname Optional filename stem (recording topic)
     * @return bool False on failure (caller shows error). Does not return on success.
     */
    public function stream_download_video_file(int $videoid, string $fallbackname = ''): bool {
        $streamurl = rtrim((string) ($this->config->streamurl ?? ''), '/');
        $streamkey = (string) ($this->config->streamkey ?? '');
        if ($streamurl === '' || $streamkey === '' || $videoid < 1) {
            return false;
        }

        $endpoint = $streamurl . '/webservice/api/video-download?videoid=' . $videoid;

        $contenttype = 'application/octet-stream';
        $contentdisposition = '';
        $contentlength = null;
        $httpcode = 0;
        $headerssent = false;
        $errorbody = '';

        // Match Moodle \curl defaults (local/dev certs often fail OpenSSL verify).
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => [
                        'Authorization: Bearer ' . $streamkey,
                        'Accept: */*',
                ],
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_HEADER => false,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => function ($curl, $header) use (
                        &$contenttype,
                        &$contentdisposition,
                        &$contentlength
                ) {
                    $len = strlen($header);
                    $trimmed = trim($header);
                    if ($trimmed === '') {
                        return $len;
                    }
                    if (stripos($trimmed, 'Content-Type:') === 0) {
                        $contenttype = trim(substr($trimmed, strlen('Content-Type:')));
                    } else if (stripos($trimmed, 'Content-Disposition:') === 0) {
                        $contentdisposition = trim(substr($trimmed, strlen('Content-Disposition:')));
                    } else if (stripos($trimmed, 'Content-Length:') === 0) {
                        $contentlength = (int) trim(substr($trimmed, strlen('Content-Length:')));
                    }
                    return $len;
                },
                CURLOPT_WRITEFUNCTION => function ($curl, $data) use (
                        &$httpcode,
                        &$headerssent,
                        &$errorbody,
                        &$contenttype,
                        &$contentdisposition,
                        &$contentlength,
                        $videoid,
                        $fallbackname
                ) {
                    if (!$headerssent) {
                        $httpcode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
                        $isjson = (stripos($contenttype, 'application/json') !== false);
                        $lookslikejson = ($data !== '' && ($data[0] === '{' || $data[0] === '['));

                        if ($httpcode !== 200 || $isjson || $lookslikejson) {
                            $errorbody .= $data;
                            return strlen($data);
                        }

                        while (ob_get_level()) {
                            ob_end_clean();
                        }

                        header('Content-Type: ' . $contenttype);
                        if ($contentdisposition !== '') {
                            header('Content-Disposition: ' . $contentdisposition);
                        } else {
                            $name = $fallbackname !== '' ? $fallbackname : ('video-' . $videoid);
                            $name = clean_filename($name);
                            if (!preg_match('/\.(mp4|webm|mov|mkv)$/i', $name)) {
                                $name .= '.mp4';
                            }
                            header('Content-Disposition: attachment; filename="' . $name . '"');
                        }
                        if (!empty($contentlength)) {
                            header('Content-Length: ' . $contentlength);
                        }
                        header('Cache-Control: private, no-transform, no-store, must-revalidate');
                        header('Pragma: no-cache');
                        $headerssent = true;
                    }

                    if ($errorbody !== '') {
                        $errorbody .= $data;
                        return strlen($data);
                    }

                    echo $data;
                    return strlen($data);
                },
        ]);

        $ok = curl_exec($ch);
        if (!$httpcode) {
            $httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        $errno = curl_errno($ch);
        $curlerror = curl_error($ch);
        curl_close($ch);

        if ($headerssent) {
            if (!empty($this->pendingdownloadlog['recid'])) {
                $this->log_recording_action(
                        (int) $this->pendingdownloadlog['recid'],
                        'download',
                        true,
                        get_string('downloadlogged', 'local_stream', $this->pendingdownloadlog['recid']),
                        (string) ($this->pendingdownloadlog['detail'] ?? '')
                );
            }
            // Binary already started; finish the response.
            exit;
        }

        if ($errno || $ok === false || $httpcode !== 200 || $errorbody !== '') {
            debugging(
                    'local_stream video-download failed: videoid=' . $videoid .
                    ' http=' . $httpcode .
                    ' errno=' . $errno .
                    ' error=' . $curlerror .
                    ' body=' . substr($errorbody, 0, 500),
                    DEBUG_DEVELOPER
            );
            return false;
        }

        // Empty successful body is still a failure for a video download.
        return false;
    }

    /**
     * Convert seconds to HH:MM:SS format.
     *
     * This method takes a number of seconds and converts it into a string representation in the format HH:MM:SS.
     *
     * @param int $seconds The number of seconds to convert.
     * @return string The formatted time string in HH:MM:SS.
     */
    public function seconds_to_hms($seconds) {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $remainingseconds = round($seconds % 60);

        // Add leading zeros if needed.
        $hours = $hours < 10 ? '0' . $hours : $hours;
        $minutes = $minutes < 10 ? '0' . $minutes : $minutes;
        $remainingseconds = $remainingseconds < 10 ? '0' . $remainingseconds : $remainingseconds;

        return $hours . ':' . $minutes . ':' . $remainingseconds;
    }

    /**
     * Remove embedded mod_stream. For collection_mode, deletes the whole activity and clears all recordings pointing at it.
     *
     * @param \stdClass $meeting local_stream_rec row (updated when not dry-run).
     * @param bool $dryrun If true, log only.
     * @param callable|null $log function(string $msg): void; default mtrace.
     * @return bool True when done (including nothing to remove).
     */
    public function remove_embedded_stream_activity($meeting, $dryrun = false, $log = null) {
        global $DB;

        $logfn = $log ?? function(string $msg): void {
            mtrace($msg);
        };

        if (empty($meeting->moduleid)) {
            return true;
        }

        if ((int) $this->config->platform === self::PLATFORM_TEAMS
                && $this->delete_embedded_url_activity($meeting, $dryrun, $logfn)) {
            return true;
        }

        if (!$DB->get_manager()->table_exists('stream')) {
            if (!$dryrun) {
                $meeting->moduleid = 0;
                $meeting->embedded = 0;
                $meeting->embedded_at = 0;
                $DB->update_record('local_stream_rec', $meeting);
            }
            $logfn('Recording #' . $meeting->id . ': no course activity to remove; cleared embed flags.');
            return true;
        }

        $stream = $DB->get_record('stream', ['id' => (int) $meeting->moduleid]);
        if (!$stream) {
            if (!$dryrun) {
                $meeting->moduleid = 0;
                $meeting->embedded = 0;
                $meeting->embedded_at = 0;
                $DB->update_record('local_stream_rec', $meeting);
            }
            $logfn('Recording #' . $meeting->id . ': stream row missing; cleared embed flags.');
            return true;
        }

        $cm = get_coursemodule_from_instance('stream', $stream->id, $stream->course);

        if (!empty($stream->collection_mode)) {
            $affected = $DB->count_records('local_stream_rec', ['moduleid' => $stream->id]);
            if ($dryrun) {
                $logfn('[dry-run] Would delete collection mod_stream #' . $stream->id . ' (course ' . $stream->course .
                        ') and clear embed flags on ' . $affected . ' recording row(s).');
                return true;
            }
            if ($cm) {
                course_delete_module($cm->id);
            }
            $DB->execute(
                    'UPDATE {local_stream_rec} SET moduleid = 0, embedded = 0, embedded_at = 0 WHERE moduleid = :sid',
                    ['sid' => $stream->id]
            );
            $meeting->moduleid = 0;
            $meeting->embedded = 0;
            $meeting->embedded_at = 0;
            return true;
        }

        if ($dryrun) {
            $logfn('[dry-run] Would delete mod_stream instance #' . $stream->id . ' (course ' . $stream->course . ').');
        } else {
            if ($cm) {
                course_delete_module($cm->id);
            }
            $meeting->moduleid = 0;
            $meeting->embedded = 0;
            $meeting->embedded_at = 0;
            $DB->update_record('local_stream_rec', $meeting);
        }
        return true;
    }

    /**
     * Delete a Teams URL activity stored in moduleid.
     *
     * @param \stdClass $meeting
     * @param bool $dryrun
     * @param callable $logfn
     * @return bool True when an URL activity was found.
     */
    private function delete_embedded_url_activity($meeting, $dryrun, callable $logfn): bool {
        global $CFG, $DB;

        if (empty($meeting->course) || !$DB->get_manager()->table_exists('url')) {
            return false;
        }
        $url = $DB->get_record('url', ['id' => (int) $meeting->moduleid, 'course' => (int) $meeting->course]);
        if (!$url) {
            return false;
        }
        $cm = get_coursemodule_from_instance('url', $url->id, $url->course);
        if (!$cm) {
            return false;
        }
        $wanted = 'meeting-' . ($meeting->meetingid ?? '');
        $same = $wanted !== 'meeting-' && (string) $cm->idnumber === $wanted;
        if (!$same && !empty($meeting->fileid) && strlen((string) $meeting->fileid) >= 12) {
            $same = strpos((string) $url->externalurl, (string) $meeting->fileid) !== false;
        }
        if (!$same) {
            return false;
        }
        if ($dryrun) {
            $logfn('[dry-run] Would delete URL activity #' . $url->id . ' in course #' . $url->course . '.');
            return true;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        course_delete_module($cm->id);
        $meeting->moduleid = 0;
        $meeting->embedded = 0;
        $meeting->embedded_at = 0;
        $DB->update_record('local_stream_rec', $meeting);
        $logfn('Deleted URL activity #' . $url->id . ' in course #' . $url->course . '.');
        return true;
    }

    /**
     * Playback URL opened by a Teams URL activity.
     *
     * @param \stdClass $meeting
     * @return string
     */
    public function teams_playback_url($meeting): string {
        $url = $this->get_meeting($meeting);
        if ($url instanceof \moodle_url) {
            $url = $url->out(false);
        }
        $url = is_string($url) ? $url : '';
        if ($url === '' || stripos($url, '/watch/') !== false || stripos($url, 'web=1') !== false) {
            return $url;
        }
        $join = strpos($url, '?') === false ? '?' : '&';
        return $url . $join . 'web=1&csf=1';
    }

    /**
     * Activity name shared by stream and URL embeds.
     *
     * @param \stdClass $meeting
     * @param \stdClass|null $recordingdata
     * @return string
     */
    private function recording_activity_name($meeting, $recordingdata = null): string {
        if (!empty($this->config->hidetopic)) {
            $meeting->topic = '';
        }
        $name = !empty($this->config->prefix) ? ($this->config->prefix . ' ' . $meeting->topic) : (string) $meeting->topic;
        if (!empty($this->config->addrecordingtype) && isset($recordingdata->recording_type)) {
            $name .= ' ' . $this->convert_camel_case($recordingdata->recording_type);
        }
        if (!empty($this->config->adddate)) {
            $name .= ' (' . userdate(strtotime($meeting->starttime)) . ')';
        }
        return $name;
    }

    /**
     * Add a Zoom meeting module to a course.
     *
     * This method creates a new module in the specified course with information from the Zoom meeting.
     * For Zoom platform, it finds existing mod_stream instances with collection_mode=true and adds
     * the video to the collection.
     *
     * @param stdClass $meeting The Zoom meeting information.
     * @return int|bool The ID of the created module or false if the module creation fails.
     */
    public function add_module($meeting) {
        global $DB;

        $this->apply_embed_preferences_for_email($meeting->email ?? '');

        $meeting->idnumber = 'meeting-' . $meeting->meetingid;

        // Teams links are ordinary URL activities. mod_stream is not required.
        if ((int) $this->config->platform === self::PLATFORM_TEAMS) {
            global $CFG;
            require_once($CFG->dirroot . '/local/stream/classes/teams_link_sync.php');
            require_once($CFG->libdir . '/resourcelib.php');
            if ($existing = \local_stream\teams_link_sync::find_existing_stream($this, $meeting)) {
                $meeting->reusedexisting = 1;
                $meeting->placedmodulename = $existing->modname ?? 'url';
                mtrace('Teams: recording #' . $meeting->id . ' already in course #' . $existing->course
                        . ' as ' . $meeting->placedmodulename . ' #' . $existing->id
                        . '; not creating another activity.');
                return (object) ['id' => $existing->id];
            }

            $playurl = $this->teams_playback_url($meeting);
            if ($playurl === '') {
                mtrace('Teams: recording #' . $meeting->id . ' has no playback link; not creating an activity.');
                return false;
            }
            $recordingdata = isset($meeting->recordingdata) ? json_decode($meeting->recordingdata) : null;
            $moduledata = new \stdClass();
            $moduledata->course = $meeting->course;
            $moduledata->modulename = 'url';
            $moduledata->section = 0;
            $moduledata->idnumber = $meeting->idnumber;
            $moduledata->visible = ($this->config->hidefromstudents ? 0 : 1);
            $moduledata->externalurl = $playurl;
            $moduledata->display = RESOURCELIB_DISPLAY_OPEN;
            $moduledata->introeditor = [
                    'text' => '',
                    'format' => FORMAT_HTML,
            ];
            $moduledata->name = $this->recording_activity_name($meeting, $recordingdata);
            $meeting->placedmodulename = 'url';
            return create_module($moduledata);
        }

        // For Zoom platform, handle mod_stream collection mode.
        // The course-code CLI can force this off so each recording stays its own activity.
        if ($this->zoomembedcollection !== false
                && $this->config->platform == $this::PLATFORM_ZOOM && $meeting->streamid
                && $DB->get_manager()->table_exists('stream')) {
            // Find mod_stream instances with collection_mode=true in the specified course
            $streaminstances = $DB->get_records('stream', [
                    'course' => $meeting->course,
                    'collection_mode' => 1
            ]);

            if (!empty($streaminstances)) {
                // Use the first available stream instance (you can modify this logic as needed)
                $streaminstance = reset($streaminstances);

                // Add the new video ID to the existing collection
                $currentidentifiers = !empty($streaminstance->identifier) ? explode(',', $streaminstance->identifier) : [];
                $currentvideoorder = !empty($streaminstance->video_order) ? json_decode($streaminstance->video_order, true) : [];

                // Add new video ID if not already present
                if (!in_array($meeting->streamid, $currentidentifiers)) {
                    $currentidentifiers[] = $meeting->streamid;
                    $currentvideoorder[] = (string)$meeting->streamid;

                    // Update the stream instance
                    $streaminstance->identifier = implode(',', $currentidentifiers);
                    $streaminstance->video_order = json_encode($currentvideoorder);
                    $streaminstance->timemodified = time();

                    $DB->update_record('stream', $streaminstance);

                    // Return the existing stream instance ID
                    return (object)['id' => $streaminstance->id];
                }

                return (object)['id' => $streaminstance->id];
            }
        }

        // Original module creation logic for other platforms or when no collection mode instance exists
        $moduledata = new \stdClass();
        $moduledata->course = $meeting->course;
        $moduledata->modulename = 'stream';
        $moduledata->section = 0;
        $moduledata->idnumber = $meeting->idnumber;
        $moduledata->visible = ($this->config->hidefromstudents ? 0 : 1);
        $moduledata->contentformat = FORMAT_HTML;
        $moduledata->introeditor = [
                'text' => '',
                'format' => true,
        ];

        // Collection mode: site default only for the first activity, or always when the CLI asks for a playlist.
        if ($this->config->platform == $this::PLATFORM_ZOOM && $DB->get_manager()->table_exists('stream')) {
            if ($this->zoomembedcollection === true) {
                $moduledata->collection_mode = 1;
            } else if ($this->zoomembedcollection === null && !empty($this->config->defaultcollectionmode)) {
                $existingstreams = $DB->count_records('stream', ['course' => $meeting->course]);
                if ($existingstreams == 0) {
                    $moduledata->collection_mode = 1;
                }
            }
        }

        if (isset($meeting->recordingdata)) {
            $recordingdata = json_decode($meeting->recordingdata);
        }

        // mod_stream.identifier is NOT NULL with no DB default — always set a non-empty value.
        $moduledata->identifier = !empty($meeting->streamid) ? (string) $meeting->streamid : 'external';

        if ($this->config->storage == $this::STORAGE_NODOWNLOAD) {
            $recordingurl = '';

            if ($this->config->platform == $this::PLATFORM_WEBEX
                    && isset($recordingdata) && !empty($recordingdata->playbackUrl)) {
                $recordingurl = '<a target="_blank" href="' . $recordingdata->playbackUrl . '">לחץ/י כאן לצפייה בהקלטה</a>';
            } else if ($this->config->platform == $this::PLATFORM_ZOOM
                    && isset($recordingdata) && !empty($recordingdata->play_url)) {
                $recordingurl = '<a target="_blank" href="' . $recordingdata->play_url . '">לחץ/י כאן לצפייה בהקלטה</a>';
            } else if ($this->config->platform == $this::PLATFORM_TEAMS) {
                // Teams: OneDrive URL for playback without download.
                $teamsurl = $this->get_meeting($meeting) . '?web=1&csf=1';
                $recordingurl = '<a href="' . $teamsurl . '">לחץ/י כאן לצפיה ישירה בהקלטה</a>';
            }

            if ($recordingurl !== '') {
                $moduledata->introeditor['text'] .= $recordingurl;
            }
        }

        $moduledata->name = $this->recording_activity_name($meeting, $recordingdata ?? null);
        $moduledata->topic = $meeting->topic;

        return create_module($moduledata);
    }

    /**
     * Update a module based on the provided meeting information.
     *
     * This function creates or updates a 'page' module with information from the given meeting.
     *
     * @param \stdClass $meeting The meeting object containing information to update or create the module.
     * @return int|false The ID of the created or updated module on success, or false on failure.
     */
    public function update_module($meeting) {
        global $DB;

        $this->apply_embed_preferences_for_email($meeting->email ?? '');

        if ($meeting->moduleid) {
            if ((int) $this->config->platform === self::PLATFORM_TEAMS
                    && $DB->get_manager()->table_exists('url')) {
                $url = $DB->get_record('url', ['id' => $meeting->moduleid, 'course' => $meeting->course]);
                if ($url) {
                    $cm = get_coursemodule_from_instance('url', $url->id, $url->course);
                    if ($cm) {
                        $url->name = $this->recording_activity_name($meeting);
                        $DB->update_record('url', $url);
                        course_modinfo::purge_course_module_cache($meeting->course, $cm->id);
                        return $url->id;
                    }
                }
            }
            if (!$DB->get_manager()->table_exists('stream')) {
                return false;
            }
            $cm = get_coursemodule_from_instance('stream', $meeting->moduleid);
            $stream = $DB->get_record('stream', ['id' => $meeting->moduleid]);
            if (!$stream || !$cm) {
                return false;
            }

            if ($this->config->prefix) {
                $stream->name = $this->config->prefix . ' ' . $meeting->topic;
            } else {
                $stream->name = $meeting->topic;
            }

            if ($this->config->adddate) {
                $stream->name .= ' (' . userdate(strtotime($meeting->starttime)) . ')';
            }

            $DB->update_record('stream', $stream);

            course_modinfo::purge_course_module_cache($meeting->course, $cm->id);
        } else {
            return false;
        }
    }

    /**
     * Determines whether the current user has the capability to edit within the local stream plugin context.
     *
     * This method checks if the current user is assigned to the 'teacher' or 'editingteacher' role, or if the user
     * is a site administrator, granting them the capability to edit in the local Stream context.
     *
     * @return bool Returns true if the user has the capability to edit, and false otherwise.
     */
    public function has_capability_to_edit() {
        global $USER, $DB;

        $cache = cache::make('local_stream', 'usercapability');
        $capability = $cache->get('capability');

        if ($capability !== false) {
            return $capability;
        }

        $teacher = $DB->get_record('role', ['shortname' => 'teacher']);
        $editingteacher = $DB->get_record('role', ['shortname' => 'editingteacher']);

        $capability = false;
        if (user_has_role_assignment($USER->id, $teacher->id) ||
                user_has_role_assignment($USER->id, $editingteacher->id) ||
                is_siteadmin($USER)) {
            $capability = true;
        }

        $cache->set('capability', $capability);

        return $capability;
    }

    /**
     * Get the course IDs that the current user is enrolled in.
     *
     * This function retrieves the course IDs for the courses in which the current user is enrolled.
     *
     * @return array An array containing the course IDs that the current user is enrolled in.
     */
    public function get_user_my_courses() {
        static $courseids;

        $courseid = optional_param('course', 0, PARAM_INT);
        if (!isset($courseids)) {
            $courseids = [];

            if ($courseid && $courseid > 0) {
                $courseids[] = $courseid;
            } else {
                $courses = enrol_get_my_courses();
                foreach ($courses as $course) {
                    if ($course->id > 0) {
                        $courseids[] = $course->id;
                    }
                }
            }
        }

        return $courseids;
    }

    /**
     * Courses the current user can view, including enrolment and course-level roles.
     *
     * @param int $requestedcourse Limit to this course when it is positive
     * @return stdClass[]
     */
    private function courses_visible_to_user(int $requestedcourse = 0): array {
        global $DB, $USER;

        $courses = [];
        $enrolled = enrol_get_my_courses(['id', 'idnumber', 'shortname', 'fullname']);
        foreach ($enrolled as $course) {
            if ((int) $course->id > 1) {
                $courses[(int) $course->id] = $course;
            }
        }
        $capable = get_user_capability_course(
                'moodle/course:view',
                (int) $USER->id,
                false,
                'idnumber, shortname, fullname'
        );
        if ($capable) {
            foreach ($capable as $course) {
                if ((int) $course->id > 1) {
                    $courses[(int) $course->id] = $course;
                }
            }
        }

        if ($requestedcourse > 1) {
            if (isset($courses[$requestedcourse])) {
                return [$requestedcourse => $courses[$requestedcourse]];
            }
            $context = context_course::instance($requestedcourse, IGNORE_MISSING);
            if ($context && has_capability('moodle/course:view', $context)) {
                $course = $DB->get_record('course', ['id' => $requestedcourse], 'id, idnumber, shortname, fullname');
                if ($course) {
                    return [(int) $course->id => $course];
                }
            }
            return [];
        }

        return $courses;
    }

    /**
     * Course codes that identify a course inside a meeting name.
     *
     * @param stdClass $course
     * @return string[]
     */
    private function course_match_codes(stdClass $course): array {
        require_once(__DIR__ . '/classes/zoom_course_embed.php');
        $text = trim(
                (string) ($course->idnumber ?? '') . ' '
                . (string) ($course->shortname ?? '') . ' '
                . (string) ($course->fullname ?? '')
        );
        return \local_stream\zoom_course_embed::course_codes($text);
    }

    /**
     * Match a course code inside a meeting name, including on SQL Server.
     *
     * SQL Server has no REGEXP. A non-digit is wrapped around the topic and the
     * code is matched with LIKE, so 803591-1-2027 does not match inside a longer number.
     *
     * @param string[] $codes
     * @param array $params
     * @param string $prefix
     * @return string
     */
    private function topic_codes_sql(array $codes, array &$params, string $prefix): string {
        global $DB;

        if ($DB->sql_regex_supported()) {
            $pattern = '(^|[^0-9])(' . implode('|', array_map(function($code) {
                return preg_quote($code, '/');
            }, $codes)) . ')([^0-9]|$)';
            $codekey = $prefix . 'code';
            $params[$codekey] = $pattern;
            return 'topic ' . $DB->sql_regex(true) . ' :' . $codekey;
        }

        $wrapped = $DB->sql_concat("'x'", 'topic', "'x'");
        $likes = [];
        $index = 0;
        foreach ($codes as $code) {
            if (!preg_match('/^[0-9]+(?:-[0-9]+)+$/', $code)) {
                continue;
            }
            $key = $prefix . 'code' . $index;
            $index++;
            $params[$key] = '%[^0-9]' . $code . '[^0-9]%';
            $likes[] = $wrapped . ' LIKE :' . $key;
        }
        if (!$likes) {
            return '1=0';
        }
        return '(' . implode(' OR ', $likes) . ')';
    }

    /**
     * SQL matching recordings that belong to the given courses.
     *
     * A short course list is expanded into IN lists. A long list is written into
     * a temporary table, because SQL Server cannot plan a query that repeats
     * thousands of course ids and topic comparisons.
     *
     * @param stdClass[] $courses
     * @param array $params
     * @param string $prefix Unique parameter prefix
     * @return string SQL expression, or 1=0 when there are no courses
     */
    private function courses_belong_sql(array $courses, array &$params, string $prefix): string {
        global $DB;

        $courseids = [];
        foreach ($courses as $course) {
            $courseid = (int) $course->id;
            if ($courseid > 1) {
                $courseids[$courseid] = $courseid;
            }
        }
        if (!$courseids) {
            return '1=0';
        }
        $courseids = array_values($courseids);

        // One IN list per clause. Stay well under SQL Server's 2100-parameter limit.
        if (count($courseids) > 200) {
            return $this->courses_belong_sql_large($courseids);
        }

        $codes = [];
        if (count($courseids) <= 60) {
            foreach ($courses as $course) {
                if ((int) $course->id <= 1) {
                    continue;
                }
                foreach ($this->course_match_codes($course) as $code) {
                    $codes[$code] = $code;
                }
            }
            if (count($codes) > 120) {
                $codes = [];
            }
        }

        $parts = [];
        list($coursesql, $courseparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, $prefix . 'c');
        $params = array_merge($params, $courseparams);
        $parts[] = "course $coursesql";

        // Zoom activities exist only when this site records with Zoom.
        if ((int) $this->config->platform === self::PLATFORM_ZOOM
                && $DB->get_manager()->table_exists('zoom')) {
            list($zoomsql, $zoomparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, $prefix . 'z');
            $params = array_merge($params, $zoomparams);
            // Compare as text. SQL Server CAST(... AS INT) overflows on an 11-digit Zoom id.
            $meetingaschar = $DB->sql_cast_to_char('meetingid');
            $parts[] = "$meetingaschar IN (SELECT meeting_id FROM {zoom} WHERE course $zoomsql)";
        }

        if ($DB->get_manager()->table_exists('stream')) {
            list($modulesql, $moduleparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, $prefix . 'm');
            $params = array_merge($params, $moduleparams);
            $parts[] = "moduleid IN (
                SELECT s.id
                  FROM {stream} s
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course $modulesql
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'stream'
            )";

            list($videosql, $videoparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, $prefix . 'v');
            $params = array_merge($params, $videoparams);
            $parts[] = "(streamid > 0 AND EXISTS (
                SELECT 1
                  FROM {stream} s
                 WHERE s.course $videosql
                   AND CONCAT(',', REPLACE(s.identifier, ' ', ''), ',')
                       LIKE CONCAT('%,', {local_stream_rec}.streamid, ',%')
            ))";
        }

        if ($codes) {
            $parts[] = $this->topic_codes_sql(array_values($codes), $params, $prefix);
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Same match as courses_belong_sql, for a course list too large to bind.
     *
     * Course ids are inserted once and every clause reads that table. Topic
     * codes are omitted: thousands of LIKE alternatives exhaust the SQL Server
     * query optimizer (error 8623).
     *
     * @param int[] $courseids
     * @return string
     */
    private function courses_belong_sql_large(array $courseids): string {
        global $DB;

        $table = $this->recording_course_temp_table($courseids);
        $coursesql = "IN (SELECT courseid FROM {{$table}})";
        $parts = ["course $coursesql"];

        if ((int) $this->config->platform === self::PLATFORM_ZOOM
                && $DB->get_manager()->table_exists('zoom')) {
            $meetingaschar = $DB->sql_cast_to_char('meetingid');
            $parts[] = "$meetingaschar IN (SELECT meeting_id FROM {zoom} WHERE course $coursesql)";
        }

        if ($DB->get_manager()->table_exists('stream')) {
            $parts[] = "moduleid IN (
                SELECT s.id
                  FROM {stream} s
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course $coursesql
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'stream'
            )";
            $parts[] = "(streamid > 0 AND EXISTS (
                SELECT 1
                  FROM {stream} s
                 WHERE s.course $coursesql
                   AND CONCAT(',', REPLACE(s.identifier, ' ', ''), ',')
                       LIKE CONCAT('%,', {local_stream_rec}.streamid, ',%')
            ))";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Temporary table of course ids shared by the count and page queries.
     *
     * @param int[] $courseids
     * @return string Table name without prefix
     */
    private function recording_course_temp_table(array $courseids): string {
        global $DB;

        static $name = null;
        if ($name !== null) {
            return $name;
        }

        $name = 'stream_usercourses';
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($name);
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['courseid']);
        $dbman->create_temp_table($table);

        $records = [];
        foreach ($courseids as $courseid) {
            $courseid = (int) $courseid;
            if ($courseid < 1) {
                continue;
            }
            $row = new \stdClass();
            $row->courseid = $courseid;
            $records[] = $row;
        }
        if ($records) {
            $DB->insert_records($name, $records);
        }

        \core_shutdown_manager::register_function(function() use ($name) {
            global $DB;
            $dbman = $DB->get_manager();
            $table = new \xmldb_table($name);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        });

        return $name;
    }

    /**
     * Recordings a student or teacher is allowed to see.
     *
     * Teachers also see recordings whose host email is their own. A course id in
     * the request or in $params limits the list to that course.
     *
     * @param array $params
     * @return string SQL fragment beginning with AND
     */
    private function user_recordings_sql(array &$params): string {
        global $DB, $USER;

        $requested = 0;
        if (!empty($params['course'])) {
            $requested = (int) $params['course'];
        }
        if ($requested < 1) {
            $requested = optional_param('course', 0, PARAM_INT);
        }

        if ($requested > 1) {
            $courses = $this->courses_visible_to_user($requested);
            $belong = $this->courses_belong_sql($courses, $params, 'usr');
        } else {
            // The dashboard has no course id. Resolve visibility in SQL so a
            // category manager does not bind every course id on the site.
            $belong = $this->broad_courses_belong_sql($params, 'usr');
        }
        if ($this->has_capability_to_edit() && !empty($USER->email) && $requested < 1) {
            $params['useremail'] = $USER->email;
            $email = $DB->sql_equal('email', ':useremail', false, false);
            return ' AND (' . $belong . ' OR ' . $email . ')';
        }

        return ' AND ' . $belong;
    }

    /**
     * Recordings visible to the current user across every course they can view.
     *
     * Uses Moodle's capability SQL (a few context paths) instead of an IN list
     * of every course. Zoom is included only when the site platform is Zoom.
     *
     * @param array $params
     * @param string $prefix
     * @return string
     */
    private function broad_courses_belong_sql(array &$params, string $prefix): string {
        global $DB, $USER;

        if (!class_exists(\core\access\get_user_capability_course_helper::class)) {
            $courses = $this->courses_visible_to_user(0);
            return $this->courses_belong_sql($courses, $params, $prefix);
        }

        list($capsql, $capparams) = \core\access\get_user_capability_course_helper::get_sql(
                (int) $USER->id,
                'moodle/course:view'
        );
        if ($capsql === false) {
            $capsql = '';
            $capparams = [];
        }

        // Dozens of direct course roles are still a small query. Thousands of
        // path comparisons are not, so those users fall back to a temp table.
        if (substr_count($capsql, '?') > 100) {
            $courses = $this->courses_visible_to_user(0);
            return $this->courses_belong_sql($courses, $params, $prefix);
        }

        $idsql = $this->visible_course_id_sql($capsql, $capparams, $params, $prefix . 'a');
        $parts = ["course IN ($idsql)"];

        if ((int) $this->config->platform === self::PLATFORM_ZOOM
                && $DB->get_manager()->table_exists('zoom')) {
            $zoomids = $this->visible_course_id_sql($capsql, $capparams, $params, $prefix . 'z');
            $meetingaschar = $DB->sql_cast_to_char('meetingid');
            $parts[] = "$meetingaschar IN (SELECT meeting_id FROM {zoom} WHERE course IN ($zoomids))";
        }

        if ($DB->get_manager()->table_exists('stream')) {
            $moduleids = $this->visible_course_id_sql($capsql, $capparams, $params, $prefix . 'm');
            $parts[] = "moduleid IN (
                SELECT s.id
                  FROM {stream} s
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course IN ($moduleids)
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'stream'
            )";

            $videoids = $this->visible_course_id_sql($capsql, $capparams, $params, $prefix . 'v');
            $parts[] = "(streamid > 0 AND EXISTS (
                SELECT 1
                  FROM {stream} s
                 WHERE s.course IN ($videoids)
                   AND CONCAT(',', REPLACE(s.identifier, ' ', ''), ',')
                       LIKE CONCAT('%,', {local_stream_rec}.streamid, ',%')
            ))";
        }

        // Course-code matches in the meeting name. Only for a modest enrolment,
        // so the dashboard of a category manager does not build thousands of LIKEs.
        $enrolled = enrol_get_my_courses(['id', 'idnumber', 'shortname', 'fullname'], null, 61);
        if (count($enrolled) <= 60) {
            $codes = [];
            foreach ($enrolled as $course) {
                if ((int) $course->id <= 1) {
                    continue;
                }
                foreach ($this->course_match_codes($course) as $code) {
                    $codes[$code] = $code;
                }
            }
            if ($codes && count($codes) <= 120) {
                $parts[] = $this->topic_codes_sql(array_values($codes), $params, $prefix . 't');
            }
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * SELECT of course ids the user can view, plus their active enrolments.
     *
     * @param string $capsql Capability SQL using ? placeholders and context alias x, or ''
     * @param array $capparams Values for those placeholders
     * @param array $params Named parameters for the outer query
     * @param string $prefix Unique prefix
     * @return string
     */
    private function visible_course_id_sql(string $capsql, array $capparams, array &$params, string $prefix): string {
        global $USER;

        $selects = [];
        if ($capsql !== '') {
            $named = $this->qm_to_named($capsql, $capparams, $params, $prefix . 'p');
            $levelkey = $prefix . 'lvl';
            $params[$levelkey] = CONTEXT_COURSE;
            $selects[] = "SELECT c.id
                            FROM {course} c
                            JOIN {context} x ON x.instanceid = c.id AND x.contextlevel = :$levelkey
                           WHERE c.id > 1 AND $named";
        }

        $useridkey = $prefix . 'uid';
        $now1 = $prefix . 'now1';
        $now2 = $prefix . 'now2';
        $uestatus = $prefix . 'uest';
        $estatus = $prefix . 'est';
        $now = time();
        $params[$useridkey] = (int) $USER->id;
        $params[$now1] = $now;
        $params[$now2] = $now;
        $params[$uestatus] = ENROL_USER_ACTIVE;
        $params[$estatus] = ENROL_INSTANCE_ENABLED;
        $selects[] = "SELECT e.courseid AS id
                        FROM {user_enrolments} ue
                        JOIN {enrol} e ON e.id = ue.enrolid
                        JOIN {course} c ON c.id = e.courseid AND c.visible = 1 AND c.id > 1
                       WHERE ue.userid = :$useridkey
                         AND ue.status = :$uestatus
                         AND e.status = :$estatus
                         AND ue.timestart < :$now1
                         AND (ue.timeend = 0 OR ue.timeend > :$now2)";

        return implode(' UNION ', $selects);
    }

    /**
     * Replace ? placeholders with unique named parameters.
     *
     * @param string $sql
     * @param array $qparams Positional values, in placeholder order
     * @param array $params Named parameter array to extend
     * @param string $prefix
     * @return string
     */
    private function qm_to_named(string $sql, array $qparams, array &$params, string $prefix): string {
        $index = 0;
        return preg_replace_callback('/\?/', function() use (&$index, $qparams, &$params, $prefix) {
            $key = $prefix . $index;
            $params[$key] = $qparams[$index];
            $index++;
            return ':' . $key;
        }, $sql);
    }

    /**
     * Retrieves users associated with Zoom meetings.
     *
     * @return array An array of user data or options.
     */
    public function get_users() {
        global $DB;

        $cache = $this->streamcache()->get('users');
        if ($cache) {
            $options = json_decode($cache);
            $options = (array) $options;
        } else {

            $options[0] = '';
            $meetings = $DB->get_records('local_stream_rec', [], 'email DESC', 'id, email');
            foreach ($meetings as $meeting) {

                $user = $DB->get_record('user', ['email' => $meeting->email]);

                if ($user) {
                    $options[$meeting->email] = fullname($user);
                } else {
                    $options[$meeting->email] = $meeting->email;
                }
            }

            $this->streamcache()->set('users', json_encode($options));
        }

        return $options;
    }

    /**
     * Retrieves meetings based on specified parameters.
     *
     * This function queries the database for meetings based on the given parameters.
     *
     * @param array $params An associative array of parameters to filter meetings.
     * @param bool|int $count If true, returns the count of meetings; if false, returns meeting data.
     * @param int $page The page number for paginated results.
     * @param int $perpage Page size. Zero uses the plugin setting.
     * @return int|array Returns the count of meetings or an array of meeting data.
     */
    public function get_meetings($params, $count = false, $page = 0, $perpage = 0) {
        global $DB;

        static $data;

        $sql = '';
        $perpage = (int) $perpage;
        if ($perpage < 1) {
            $perpage = (int) $this->config->recordingsperpage;
        }
        if ($perpage < 1) {
            $perpage = 30;
        }
        $offset = ((int) $page) * $perpage;
        unset($params['recstatus']);

        if ($params['status']) {
            $sql .= ' status IN (' . implode(',', $params['status']) . ')';
        }

        // Students and teachers see recordings of their courses. Site admins do too
        // when a course is requested, including recordings matched by course code.
        if (!is_siteadmin()) {
            $sql .= $this->user_recordings_sql($params);
            if (!$this->has_capability_to_edit()) {
                $params['studentdeleted'] = self::MEETING_STATUS_DELETED;
                $sql .= ' AND status <> :studentdeleted';
            }
        } else if (!empty($params['course'])) {
            $course = $DB->get_record('course', ['id' => (int) $params['course']], 'id, idnumber, shortname, fullname');
            $sql .= ' AND ' . $this->courses_belong_sql($course ? [$course] : [], $params, 'adm');
        }

        if (isset($params['starttime']) && $params['starttime']) {
            $sql .= ' AND starttime >= :starttime';
        }

        if (isset($params['endtime']) && $params['endtime']) {
            $sql .= ' AND endtime <= :endtime';
        }

        if (isset($params['topic']) && $params['topic']) {
            $sql .= ' AND ' . $DB->sql_like('topic', ':topic', false, false);
        }

        if (isset($params['meetingid']) && $params['meetingid']) {
            $sql .= ' AND ' . $DB->sql_like($DB->sql_cast_to_char('meetingid'), ':meetingid', false, false);
        }

        if (isset($params['email']) && $params['email'] && is_siteadmin()) {
            $sql .= ' AND ' . $DB->sql_equal('email', ':email', false, false);
        }

        if (isset($params['visible']) && $params['visible']) {
            $params['visible'] = ($params['visible'] == 2 ? 0 : 1);
            $sql .= ' AND ' . $DB->sql_equal('visible', ':visible', true, false);
        }

        unset($params['course']);

        if (isset($params['duration']) && $params['duration']) {
            $sql .= ' AND duration <= :duration';
        }

        if ($count) {
            return $DB->count_records_select('local_stream_rec', $sql, $params);;
        } else {
            if (!isset($data)) {
                $data = $DB->get_records_select('local_stream_rec', $sql, $params, 'id DESC', '*', $offset,
                        $perpage);
            }

            return $data;
        }
    }

    /**
     * Retrieves a list of courses.
     *
     * If the $all parameter is true and the user is an admin, all courses are retrieved.
     * Otherwise, only the courses that the user is enrolled in are returned.
     * The results are cached to improve performance.
     *
     * @return array An array of course IDs and their full names.
     */
    public function get_courses() {
        global $USER;

        $courseid = optional_param('course', 0, PARAM_INT);

        // Attempt to get the courses from cache.
        if (is_siteadmin()) {
            $cache = $this->streamcache()->get('admin_courses');
            if ($cache) {
                $courses = $cache;
            } else {
                $courses = get_courses();
                // Cache the fetched courses for admin.
                $this->streamcache()->set('admin_courses', $courses);
            }
        } else {
            $cache = $this->streamcache()->get('user_courses_' . $USER->id);
            if ($cache) {
                $courses = $cache;
            } else {
                $courses = enrol_get_my_courses();

                // Cache the fetched courses for the user.
                $this->streamcache()->set('user_courses_' . $USER->id, $courses);
            }
        }

        $output = [];
        $output[0] = '';
        foreach ($courses as $course) {
            if (isset($course->fullname) && $course->fullname) {
                $output[$course->id] = $course->fullname;
            }
        }

        if (isset($output[$courseid])) {
            $first = [];
            $first[$courseid] = $output[$courseid];
            unset($output[$courseid]);
            unset($output[0]);
            $output = $first + $output;
        }

        return $output;
    }

    /**
     * Process actions related to Integration recordings.
     *
     * This function is used to handle actions such as deleting, hiding, downloading, and recovering Stream recordings.
     *
     * @param moodle_url $baseurl The base URL to redirect after processing the action.
     *
     * @return void
     */
    public function hooks($baseurl) {
        global $DB, $USER;

        $id = optional_param('id', 0, PARAM_INT);
        $visible = optional_param('visible', 0, PARAM_INT);
        $action = optional_param('action', 0, PARAM_TEXT);

        if ($action == 'delete' && $id) {
            if ($this->update_recording($id, null, $this::MEETING_STATUS_DELETED)) {
                redirect($baseurl, get_string('recordingdeleted', 'local_stream', $id));
            } else {
                redirect($baseurl, get_string('error', 'local_stream'));
            }
        } else if ($action == 'hide' && $id) {
            if ($this->update_recording($id, $visible)) {
                $stingname = ($visible == 1 ? 'recordingshow' : 'recordinghidden');
                redirect($baseurl, get_string($stingname, 'local_stream', $id));
            } else {
                redirect($baseurl, get_string('error', 'local_stream'));
            }
        } else if ($action == 'download' && $id) {
            // Stream videos: proxy webservice/api/video-download (Bearer key stays server-side).
            if (!$this->download_recording($id)) {
                redirect($baseurl, get_string('errordownload', 'local_stream', $id));
            }
        } else if ($action == 'recover' && $id) {
            $ok = (bool) $this->recover_recording($id);
            if ((int) $this->config->platform === self::PLATFORM_ZOOM) {
                $stringkey = $ok ? 'recoverfromzoom' : 'recoverfromzoomfailed';
            } else {
                $stringkey = $ok ? 'recordingcycle' : 'error';
            }
            redirect($baseurl, get_string($stringkey, 'local_stream', $id));
        } else if ($action == 'recoverbulk') {
            if (!is_siteadmin()) {
                throw new moodle_exception('nopermissions', 'error', $baseurl,
                        get_string('recoverselected', 'local_stream'));
            }
            require_sesskey();
            $ids = optional_param_array('recordingids', [], PARAM_INT);
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            $returnurl = new moodle_url($baseurl, ['page' => optional_param('page', 0, PARAM_INT)]);
            if (!$ids) {
                redirect($returnurl, get_string('recoverselectednone', 'local_stream'));
            }

            \local_stream\task\notifications::queue_recover($ids, (int) $USER->id);
            redirect($returnurl, get_string('recoverbulkqueued', 'local_stream', count($ids)));
        }
    }

    /**
     * Retrieves an OAuth token for Microsoft Teams API requests.
     *
     * @return string|false The access token, or false on failure.
     */
    private function teams_get_token() {

        static $token;
        static $failed;
        if ($failed) {
            return false;
        }
        if ($token !== null) {
            return $token;
        }

        $url = 'https://login.microsoftonline.com/' . $this->config->teamstenantid . '/oauth2/v2.0/token';
        $data = [
                'grant_type' => 'client_credentials',
                'client_id' => $this->config->teamsclientid,
                'client_secret' => $this->config->teamsclientsecret,
                'scope' => 'https://graph.microsoft.com/.default',
        ];

        $options = [
                'CURLOPT_POST' => true,
                'CURLOPT_RETURNTRANSFER' => true,
        ];

        $curl = new \curl();
        $jsonresult = $curl->post($url, $data, $options);
        $response = json_decode($jsonresult);
        if (!$response || empty($response->access_token)) {
            mtrace('Teams: OAuth token request failed.');
            $failed = true;
            return false;
        }

        $token = (string) $response->access_token;
        return $token;
    }

    /**
     * GET Microsoft Graph (relative path beginning with /, or full https:// URL for @odata.nextLink).
     *
     * @param string $urlpath
     * @return array{0: string, 1: int} Response body and HTTP status code.
     */
    private function teams_graph_request_get($urlpath) {
        $tok = $this->teams_get_token();
        if ($tok === false || $tok === '') {
            return ['', 401];
        }
        $url = (strpos($urlpath, 'http') === 0) ? $urlpath : ('https://graph.microsoft.com/v1.0' . $urlpath);
        $headers = [
                'Authorization: Bearer ' . $tok,
                'Accept: application/json',
        ];
        $options = [
                'CURLOPT_RETURNTRANSFER' => true,
                'CURLOPT_HTTPHEADER' => $headers,
        ];
        $curl = new \curl();
        $body = $curl->get($url, null, $options);
        $info = $curl->get_info();
        $code = isset($info['http_code']) ? (int) $info['http_code'] : 0;
        return [(string) $body, $code];
    }

    /**
     * Makes a request to the Microsoft Teams API (JSON response).
     *
     * @param string $path The API endpoint path (or full Graph URL).
     * @return mixed Decoded object, or null on failure.
     */
    private function teams_make_request($path) {

        list($jsonresult, $code) = $this->teams_graph_request_get($path);
        if ($code >= 400) {
            $snippet = is_string($jsonresult) ? substr($jsonresult, 0, 300) : '';
            mtrace('Teams Graph error HTTP ' . $code . ' for ' . substr($path, 0, 160) .
                    ($snippet !== '' ? ' — ' . $snippet : ''));
            return null;
        }
        return json_decode($jsonresult);
    }

    /**
     * Oldest createdDateTime (Unix ts) for items to include in listing, from admin "Days to listing".
     *
     * @return int
     */
    private function teams_listing_cutoff_timestamp() {
        $days = $this->teamslistingdays !== null ? (int) $this->teamslistingdays : (int) $this->config->daystolisting;
        if ($days <= 0) {
            $midnight = strtotime('today midnight');
            return ($midnight !== false) ? $midnight : (time() - 86400);
        }
        return time() - ($days * 86400);
    }

    /**
     * Whether a drive item is new enough for the current listing window.
     *
     * @param stdClass $item Graph driveItem.
     * @param int $cutoff Unix timestamp.
     * @return bool
     */
    private function teams_item_created_not_before($item, $cutoff) {
        if (empty($item->createdDateTime)) {
            return false;
        }
        $ts = strtotime($item->createdDateTime);
        return $ts !== false && $ts >= $cutoff;
    }

    /**
     * Video file filter (mime video/* or .mp4), aligned with standalone Graph listing example.
     *
     * @param stdClass $item
     * @return bool
     */
    private function teams_sp_item_is_video_recording($item) {
        $mime = '';
        if (isset($item->file->mimeType)) {
            $mime = strtolower((string) $item->file->mimeType);
        }
        $name = strtolower((string) ($item->name ?? ''));
        if ($mime !== '' && strpos($mime, 'video/') === 0) {
            return true;
        }
        $len = strlen($name);
        if ($len >= 4 && substr($name, -4) === '.mp4') {
            return true;
        }
        return false;
    }

    /**
     * OData children URL for a folder; optional server-side createdDateTime filter.
     *
     * @param string $driveid
     * @param string $folderid Use "root" for drive root.
     * @param int $cutoff
     * @param bool $allowfilter
     * @return string Relative Graph path.
     */
    private function teams_sp_children_list_url($driveid, $folderid, $cutoff, $allowfilter) {
        $base = '/drives/' . rawurlencode($driveid) . '/items/' . rawurlencode($folderid) . '/children';
        if (!$allowfilter || !$this->teamsgraphuseserversidefilter) {
            return $base;
        }
        $cutoffiso = gmdate('Y-m-d\TH:i:s', $cutoff) . '.000Z';
        return $base . '?$filter=' . rawurlencode('createdDateTime ge ' . $cutoffiso);
    }

    /**
     * Walk one drive recursively and queue new video files (SharePoint / Teams recordings library pattern).
     *
     * @param string $driveid
     * @param string $folderid
     * @param string $logicalpath
     * @param string $drivename
     * @param int $cutoff
     * @return void
     */
    private function teams_sp_walk_drive($driveid, $folderid, $logicalpath, $drivename, $cutoff) {
        $next = $this->teams_sp_children_list_url($driveid, $folderid, $cutoff, true);
        while ($next !== '' && $next !== null) {
            list($raw, $code) = $this->teams_graph_request_get($next);
            if ($code >= 400 && $this->teamsgraphuseserversidefilter && strpos($next, '$filter=') !== false) {
                mtrace('Teams SharePoint: server-side $filter not supported; falling back to client-side date filter.');
                $this->teamsgraphuseserversidefilter = false;
                $next = $this->teams_sp_children_list_url($driveid, $folderid, $cutoff, false);
                continue;
            }
            if ($code >= 400) {
                mtrace('Teams SharePoint: list children HTTP ' . $code);
                break;
            }
            $decoded = json_decode($raw);
            if (!$decoded || empty($decoded->value)) {
                break;
            }
            foreach ($decoded->value as $item) {
                if (isset($item->folder)) {
                    $childid = isset($item->id) ? (string) $item->id : '';
                    if ($childid !== '') {
                        $subname = isset($item->name) ? (string) $item->name : '';
                        $subpath = $logicalpath === '' ? $subname : $logicalpath . '/' . $subname;
                        $this->teams_sp_walk_drive($driveid, $childid, $subpath, $drivename, $cutoff);
                    }
                    continue;
                }
                if (!$this->teams_item_created_not_before($item, $cutoff)) {
                    continue;
                }
                if (!$this->teams_sp_item_is_video_recording($item)) {
                    continue;
                }
                $this->teams_add_meeting($item, $driveid);
            }
            if (!empty($decoded->{'@odata.nextLink'})) {
                $next = $decoded->{'@odata.nextLink'};
            } else {
                $next = '';
            }
        }
    }

    /**
     * List recordings from a SharePoint site document libraries via Graph (same idea as teams_list_recordings example).
     *
     * @param string $sitesegment e.g. contoso.sharepoint.com:/sites/Recordings:
     * @return void
     */
    private function listing_teams_sharepoint_site($sitesegment) {
        $sitesegment = trim($sitesegment);
        if ($sitesegment === '') {
            return;
        }
        $this->teamsgraphuseserversidefilter = true;
        $cutoff = $this->teams_listing_cutoff_timestamp();
        $drivesresponse = $this->teams_make_request('/sites/' . $sitesegment . '/drives');
        if (!$drivesresponse || empty($drivesresponse->value)) {
            mtrace('Teams SharePoint: no drives returned (check teamssharepointsite value and Sites.Read.All / Files.Read.All).');
            return;
        }
        foreach ($drivesresponse->value as $drive) {
            $driveid = isset($drive->id) ? (string) $drive->id : '';
            $drivename = isset($drive->name) ? (string) $drive->name : '';
            if ($driveid === '') {
                continue;
            }
            mtrace('Teams SharePoint: scanning drive "' . $drivename . '" (' . $driveid . ')');
            $this->teams_sp_walk_drive($driveid, 'root', '', $drivename, $cutoff);
        }
    }

    /**
     * Fetch driveItem metadata including @microsoft.graph.downloadUrl when present.
     *
     * @param string|null $driveid When null, uses the user's default drive via /users/{email}/drive/items/...
     * @param string $owneremail
     * @param string $itemid
     * @return stdClass|null
     */
    private function teams_graph_drive_item_metadata($driveid, $owneremail, $itemid, $withselect = true) {
        if ($driveid !== null && $driveid !== '') {
            $path = '/drives/' . rawurlencode($driveid) . '/items/' . rawurlencode($itemid);
        } else {
            $path = '/users/' . rawurlencode($owneremail) . '/drive/items/' . rawurlencode($itemid);
        }
        if ($withselect) {
            $select = 'id,name,size,createdDateTime,webUrl,file';
            $path .= '?' . '$select=' . rawurlencode($select);
        }
        $obj = $this->teams_make_request($path);
        if (!$obj || (!is_object($obj) && !is_array($obj))) {
            return null;
        }
        return is_object($obj) ? $obj : (object) $obj;
    }

    /**
     * Scan decoded JSON for any download URL string (Graph sometimes nests or renames the property).
     *
     * @param mixed $data
     * @return string
     */
    private function teams_graph_find_download_url($data) {
        $arr = json_decode(json_encode($data), true);
        if (!is_array($arr)) {
            return '';
        }
        $stack = [$arr];
        while ($stack !== []) {
            $cur = array_pop($stack);
            foreach ($cur as $k => $v) {
                if (is_string($k) && is_string($v) && strpos($v, 'http') === 0) {
                    $kl = strtolower($k);
                    if ($kl === '@microsoft.graph.downloadurl' || strpos($kl, 'downloadurl') !== false) {
                        return $v;
                    }
                }
                if (is_array($v)) {
                    $stack[] = $v;
                }
            }
        }
        return '';
    }

    /**
     * Follow .../items/{id}/content redirect to obtain a time-limited file URL.
     *
     * @param string|null $driveid
     * @param string $owneremail
     * @param string $itemid
     * @return string
     */
    private function teams_fetch_content_redirect_download_url($driveid, $owneremail, $itemid) {
        $tok = $this->teams_get_token();
        if ($tok === false || $tok === '') {
            return '';
        }
        if ($driveid !== null && $driveid !== '') {
            $url = 'https://graph.microsoft.com/v1.0/drives/' . rawurlencode($driveid) . '/items/' .
                    rawurlencode($itemid) . '/content';
        } else {
            $url = 'https://graph.microsoft.com/v1.0/users/' . rawurlencode($owneremail) . '/drive/items/' .
                    rawurlencode($itemid) . '/content';
        }
        if (!function_exists('curl_init')) {
            return '';
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HEADER => true,
                CURLOPT_HTTPHEADER => [
                        'Authorization: Bearer ' . $tok,
                        'Accept: */*',
                        'Range: bytes=0-0',
                ],
                CURLOPT_CONNECTTIMEOUT => 25,
                CURLOPT_TIMEOUT => 120,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            mtrace('Teams: /content request failed for item ' . substr($itemid, 0, 24) . '…');
            curl_close($ch);
            return '';
        }
        $httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerblock = '';
        $headersize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        if ($headersize > 0) {
            $headerblock = substr((string) $response, 0, $headersize);
        }
        $redirect = '';
        if (defined('CURLINFO_REDIRECT_URL')) {
            $tmp = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            if (is_string($tmp) && strpos($tmp, 'http') === 0) {
                $redirect = $tmp;
            }
        }
        curl_close($ch);
        if ($redirect !== '') {
            return $redirect;
        }
        if (preg_match('/^Location:\s*(.+)$/mi', $headerblock, $m)) {
            return trim($m[1], " \t\r\n\"'");
        }
        if ($httpcode >= 400) {
            mtrace('Teams: /content HTTP ' . $httpcode . ' for item ' . substr($itemid, 0, 24) . '…');
        }
        return '';
    }

    /**
     * Resolve a usable download URL for a drive item (pre-auth URL or /content redirect).
     *
     * @param string|null $driveid
     * @param string $owneremail
     * @param string $itemid
     * @param stdClass|null $detail Metadata from teams_graph_drive_item_metadata (optional).
     * @return string
     */
    private function teams_resolve_drive_item_download_url($driveid, $owneremail, $itemid, $detail) {
        $fromdetail = '';
        if ($detail) {
            $fromdetail = $this->teams_graph_find_download_url($detail);
        }
        if ($fromdetail !== '') {
            return $fromdetail;
        }
        return $this->teams_fetch_content_redirect_download_url($driveid, $owneremail, $itemid);
    }

    /**
     * Resolve a fresh pre-authenticated download URL for a Graph drive item.
     *
     * @param string|null $driveid SharePoint drive id when known.
     * @param string $owneremail Used for OneDrive paths when driveid is empty.
     * @param string $itemid Graph drive item id.
     * @param mixed|null $hint Listing payload to scan first (optional).
     * @return string Download URL or empty string.
     */
    private function teams_graph_resolve_download_url($driveid, $owneremail, $itemid, $hint = null) {
        $fromhint = $hint !== null ? $this->teams_graph_find_download_url($hint) : '';
        if ($fromhint !== '') {
            return $fromhint;
        }

        $drivearg = ($driveid !== null && $driveid !== '') ? $driveid : null;
        $detail = $this->teams_graph_drive_item_metadata($drivearg, $owneremail, $itemid, true);
        $download = $this->teams_resolve_drive_item_download_url($drivearg, $owneremail, $itemid, $detail);
        if ($download !== '') {
            return $download;
        }

        $detailfull = $this->teams_graph_drive_item_metadata($drivearg, $owneremail, $itemid, false);
        return $this->teams_resolve_drive_item_download_url($drivearg, $owneremail, $itemid, $detailfull);
    }

    /**
     * Refresh Graph pre-authenticated download URL before Stream ingest (URLs expire).
     *
     * @param stdClass $meeting Row from local_stream_rec (updated in DB when a new URL is found).
     * @return bool True when a new download URL was stored.
     */
    public function teams_refresh_recording_download_url($meeting) {
        global $DB;
        if (empty($meeting->recordingdata) || empty($meeting->email)) {
            return false;
        }
        $rd = json_decode($meeting->recordingdata);
        if (!$rd || empty($rd->fileid)) {
            return false;
        }
        $fileid = (string) $rd->fileid;
        $driveid = isset($rd->driveid) ? (string) $rd->driveid : '';
        if ($driveid === '' && !empty($meeting->meetingdata)) {
            $md = json_decode($meeting->meetingdata);
            if ($md && !empty($md->driveId)) {
                $driveid = (string) $md->driveId;
            }
        }
        $drivearg = ($driveid !== '') ? $driveid : null;
        $download = $this->teams_graph_resolve_download_url($drivearg, (string) $meeting->email, $fileid);
        if ($download === '') {
            mtrace('Teams: could not refresh download URL for recording #' . $meeting->id .
                    ' (drive ' . ($driveid !== '' ? 'yes' : 'no') . ', fileid ' . substr($fileid, 0, 20) . '…)');
            return false;
        }
        $rd->download_url = $download;
        $detail = $this->teams_graph_drive_item_metadata($drivearg, (string) $meeting->email, $fileid, true);
        if ($detail && !empty($detail->webUrl)) {
            $rd->play_url = $detail->webUrl;
        }
        if ($driveid !== '' && empty($rd->driveid)) {
            $rd->driveid = $driveid;
        }
        $meeting->recordingdata = json_encode($rd);
        $DB->update_record('local_stream_rec', $meeting);
        mtrace('Teams: refreshed download URL for recording #' . $meeting->id);
        return true;
    }

    /**
     * Retrieves the owners of Microsoft Teams groups.
     *
     * @return array The list of owner emails.
     */
    private function teams_groups_owners() {
        $groups = $this->teams_make_request('/groups');
        if (!$groups || empty($groups->value)) {
            mtrace('Teams: could not list groups (missing token or Group.Read.All / etc.).');
            return [];
        }

        $tmpgroups = [];
        $tmpowners = [];
        $tmp = [];

        foreach ($groups->value as $group) {
            $tmpowners[$group->id] = $this->teams_make_request('/groups/' . $group->id . '/owners');
            if (empty($tmpowners[$group->id]->value)) {
                continue;
            }
            foreach ($tmpowners[$group->id]->value as $owner) {
                if (empty($owner->mail) || strpos($owner->mail, 'moodle@') === false) {
                    mtrace('Skipping Group ID: ' . $group->id);
                    continue;
                }
                $tmpgroups[] = $group->id;
            }
        }

        $userlistfiler = explode("\n", trim($this->config->teamsusersfilter ?? ''));

        foreach ($tmpgroups as $tmpgroup) {
            if (empty($tmpowners[$tmpgroup]->value)) {
                continue;
            }
            foreach ($tmpowners[$tmpgroup]->value as $owner) {
                if (empty($owner->mail)) {
                    continue;
                }

                $allow = false;
                foreach ($userlistfiler as $username) {
                    $username = trim($username);
                    if ($username !== '' && strpos($owner->mail, $username) !== false) {
                        $allow = true;
                        break;
                    }
                }

                if (!in_array($owner->mail, $tmp) && $allow) {
                    mtrace('Group ID: ' . $tmpgroup . ' Owner: ' . $owner->mail);
                    $tmp[] = $owner->mail;
                }
            }
        }

        return $tmp;
    }

    /**
     * Recursively retrieves files from a user's Microsoft Teams drive.
     *
     * @param string $owneremail The owner's email address.
     * @param string $id The ID of the drive item.
     * @return array The list of video files.
     */
    private function teams_get_files_recursive($owneremail, $id) {
        $allfiles = [];
        $nextlink = '/users/' . rawurlencode($owneremail) . '/drive/items/' . rawurlencode($id) . '/children';

        // Iterate through subfolders and make recursive calls.
        while ($nextlink) {
            $response = $this->teams_make_request($nextlink);
            if (!$response || !isset($response->value)) {
                break;
            }

            foreach ($response->value as $file) {
                $allfiles[] = $file;
                if (isset($file->folder) && $file->folder->childCount > 0) {
                    $subfolderfiles = $this->teams_get_files_recursive($owneremail, $file->id);
                    $allfiles = array_merge($allfiles, $subfolderfiles);
                }
            }

            // Check for next page.
            $nextlink = isset($response->{'@odata.nextLink'}) ?
                    str_replace('https://graph.microsoft.com/v1.0', '', $response->{'@odata.nextLink'}) : null;
        }

        // Filter files of type 'video/mp4'.
        $filteredfiles = array_filter($allfiles, function($file) {
            return isset($file->file) && $file->file->mimeType === 'video/mp4';
        });

        return array_values($filteredfiles);
    }

    /**
     * Retrieves video files for a specific owner from Microsoft Teams.
     *
     * @param string $owneremail The owner's email address.
     */
    private function teams_get_owner_files($owneremail) {

        $root = $this->teams_make_request('/users/' . rawurlencode($owneremail) . '/drive/root/children');
        if (!$root || empty($root->value)) {
            return;
        }
        $cutoff = $this->teams_listing_cutoff_timestamp();
        foreach ($root->value as $dir) {
            mtrace('Checking folder: ' . $dir->name);
            $files = $this->teams_get_files_recursive($owneremail, $dir->id);
            foreach ($files as $file) {
                if ($this->teams_item_created_not_before($file, $cutoff)) {
                    mtrace('Meeting is within listing window (days to listing / today).');
                    $this->teams_add_meeting($file, null);
                }
            }
        }
    }

    /**
     * Configured fallback owner email, or primary site admin when unset.
     *
     * @return string Lowercase email, or empty if none available.
     */
    private function teams_fallback_owner_email(): string {
        $configured = isset($this->config->teamsfallbackemail)
                ? strtolower(trim((string) $this->config->teamsfallbackemail))
                : '';
        if ($configured !== '' && strpos($configured, '@') !== false) {
            return $configured;
        }

        $admin = get_admin();
        if ($admin && !empty($admin->email) && strpos($admin->email, '@') !== false) {
            return strtolower(trim($admin->email));
        }

        return '';
    }

    /**
     * Read email from a Graph identitySet (createdBy / lastModifiedBy).
     *
     * @param mixed $identity Graph identitySet object.
     * @return string
     */
    private function teams_identity_set_email($identity): string {
        if (!$identity || !is_object($identity) || !isset($identity->user) || !is_object($identity->user)) {
            return '';
        }
        $user = $identity->user;
        if (!empty($user->email) && strpos($user->email, '@') !== false) {
            return strtolower(trim((string) $user->email));
        }
        if (!empty($user->userPrincipalName) && strpos($user->userPrincipalName, '@') !== false) {
            return strtolower(trim((string) $user->userPrincipalName));
        }
        return '';
    }

    /**
     * Owner email for a drive item: Graph creator/modifier, then admin fallback.
     *
     * @param object $data Graph driveItem.
     * @return string
     */
    private function teams_resolve_owner_email($data): string {
        foreach (['createdBy', 'lastModifiedBy'] as $field) {
            if (isset($data->$field)) {
                $email = $this->teams_identity_set_email($data->$field);
                if ($email !== '') {
                    return $email;
                }
            }
        }
        return $this->teams_fallback_owner_email();
    }

    /**
     * Parses course id and section name from a Teams recording file name.
     *
     * Expected prefix: "קורס {id}, {section name}, ..." e.g.
     * "קורס 736, מבוגר עיניים אאג 3, הנושא ...-הקלטת פגישה.mp4"
     *
     * @param string $data Recording display name / topic.
     * @return array{courseid: int, sectionname: string}
     */
    public function teams_course_data($data) {
        $data = trim((string) $data);
        $data = preg_replace('/\.(mp4|mov|webm|mkv|m4v)$/iu', '', $data);

        $courseid = -1;
        $sectionname = '';

        if (preg_match('/^קורס\s+(\d+)\s*,\s*(.*?)(?:\s*,|$)/u', $data, $matches)) {
            $courseid = (int) $matches[1];
            $sectionname = trim($matches[2]);
        } else {
            $parts = explode(',', $data);
            if (isset($parts[0]) && mb_strpos($parts[0], 'קורס') !== false) {
                $digits = preg_replace('/\D/u', '', $parts[0]);
                if ($digits !== '') {
                    $courseid = (int) $digits;
                }
                if (isset($parts[1])) {
                    $sectionname = trim($parts[1]);
                }
            }
        }

        if ($courseid <= 0) {
            $courseid = -1;
        }

        return [
                'courseid' => $courseid,
                'sectionname' => $sectionname,
        ];
    }

    /**
     * Adds a meeting to the database (Teams / Graph drive item).
     *
     * @param object $data Graph driveItem from listing.
     * @param string|null $driveid When set (SharePoint site drives), stored for download URL refresh.
     * @return bool True if the meeting was added, false otherwise.
     */
    public function teams_add_meeting($data, $driveid = null) {
        global $DB;

        if (empty($data->id)) {
            return false;
        }

        $drivearg = ($driveid !== null && $driveid !== '') ? $driveid : null;
        $itemid = (string) $data->id;
        $dedupekey = 't_' . substr(sha1(($drivearg ?? '') . '|' . $itemid), 0, 40);

        if ($exists = $DB->get_record('local_stream_rec', ['recordingid' => $dedupekey])) {
            if ($this->resetexistingstatus) {
                $this->reset_recording_to_initial_status($exists);
                return true;
            }
            mtrace('Skip Meeting: ' . $itemid);
            return false;
        }

        // fileid is XMLDB text — get_record() conditions are rejected when debugging is on; use sql_compare_text.
        $filewhere = $DB->sql_compare_text('fileid', 4000) . ' = :teamsfileid';
        if ($exists = $DB->get_record_select('local_stream_rec', $filewhere, ['teamsfileid' => $itemid])) {
            if ($this->resetexistingstatus) {
                $this->reset_recording_to_initial_status($exists);
                return true;
            }
            mtrace('Skip Meeting (fileid): ' . $itemid);
            return false;
        }

        $email = $this->teams_resolve_owner_email($data);
        if ($email === '') {
            mtrace('Skip Meeting (no owner email and no site admin fallback): ' . $itemid);
            return false;
        }

        $download = $this->teams_graph_resolve_download_url($drivearg, $email, $itemid, $data);
        if ($download === '') {
            mtrace('Skip Meeting (no download URL): ' . $itemid);
            return false;
        }

        // Rich Teams meeting object (OneDrive) vs plain SharePoint file.
        if (isset($data->source->threadId, $data->media->recordingStartDateTime, $data->video->duration)) {
            $start = new DateTime($data->media->recordingStartDateTime);
            $start = $start->format("Y-m-d\TH:i:s\Z");
            $duration = $this->seconds_to_hms($data->video->duration / 1000);
            $meetingid = strtotime($data->createdDateTime);
            $topic = $data->name;
        } else {
            $created = isset($data->createdDateTime) ? strtotime($data->createdDateTime) : false;
            $start = ($created !== false) ? gmdate('Y-m-d\TH:i:s\Z', $created) : gmdate('Y-m-d\TH:i:s\Z');
            $duration = '00:00:00';
            if (isset($data->video->duration)) {
                $duration = $this->seconds_to_hms(((int) $data->video->duration) / 1000);
            }
            $topic = isset($data->name) ? (string) $data->name : 'Recording';
            $meetingid = ($created !== false) ? $created : time();
        }

        $currdate = gmdate('Y-m-d\TH:i:s\Z');
        $newrecording = new stdClass();
        $newrecording->topic = $topic;
        $coursedata = $this->teams_course_data($topic);
        if ($coursedata['courseid'] > 0 && $DB->record_exists('course', ['id' => $coursedata['courseid']])) {
            $newrecording->course = $coursedata['courseid'];
        }
        $newrecording->recordingid = $dedupekey;
        $newrecording->meetingid = (int) $meetingid;
        $newrecording->email = $email;
        $newrecording->timecreated = time();
        $newrecording->duration = $duration;
        $newrecording->endtime = $currdate;
        $newrecording->embedded = 0;
        $newrecording->visible = $this->recording_visible_for_host($newrecording->email ?? '');

        $rd = [
                'download_url' => $download,
                'fileid' => $itemid,
                'file_size' => isset($data->size) ? (int) $data->size : 0,
                'play_url' => isset($data->webUrl) ? (string) $data->webUrl : '',
        ];
        if ($drivearg !== null) {
            $rd['driveid'] = $drivearg;
        }
        $newrecording->recordingdata = json_encode($rd);
        $newrecording->starttime = $start;
        $newrecording->fileid = $itemid;
        $newrecording->meetingdata = json_encode(['graphItemId' => $itemid, 'driveId' => $drivearg]);

        // Publish immediately.
        if ($this->config->storage == $this::STORAGE_NODOWNLOAD) {
            $newrecording->status = $this::MEETING_STATUS_READY;
        }

        $DB->insert_record('local_stream_rec', $newrecording);

        mtrace('Added Meeting: ' . $itemid);

        return true;
    }

    /**
     * Lists Microsoft Teams recordings.
     */
    public function listing_teams() {

        $site = isset($this->config->teamssharepointsite) ? trim((string) $this->config->teamssharepointsite) : '';
        if ($site !== '') {
            mtrace('Teams: listing from SharePoint site (Graph drives).');
            $this->listing_teams_sharepoint_site($site);
            return;
        }

        foreach ($this->teams_groups_owners() as $owner) {
            mtrace('Checking Recording for: ' . $owner);
            $this->teams_get_owner_files($owner);
        }
    }

    /**
     * Clean text for Stream API (remove emoji / control chars; keep Hebrew & Latin).
     *
     * @param string $text
     * @return string
     */
    public function sanitize_stream_text(string $text): string {
        // Emoji & pictographs.
        $text = preg_replace('/[\x{1F000}-\x{1FFFF}]/u', '', $text) ?? $text;
        // Misc symbols (☀– домини), dingbats.
        $text = preg_replace('/[\x{2600}-\x{27BF}]/u', '', $text) ?? $text;
        // Variation selectors / ZWJ (often left after emoji).
        $text = preg_replace('/[\x{FE00}-\x{FE0F}\x{200D}]/u', '', $text) ?? $text;
        // Control characters (keep normal whitespace).
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        // Fancy quotes → plain ASCII quote.
        $text = str_replace(
                ["\u{201C}", "\u{201D}", "\u{201E}", "\u{201F}", "\u{00AB}", "\u{00BB}"],
                '"',
                $text
        );
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    /**
     * Uploads a video stream to a given URL.
     *
     * @param array $data The data to upload.
     * @return mixed The stream ID if successful, false otherwise.
     */
    public function upload_stream($data) {

        $url = rtrim((string) ($this->config->streamurl ?? ''), '/') . '/webservice/api/v1';

        // Sanitize free-text fields that may contain emoji / special chars from Zoom topics.
        $sanitized = [];
        foreach (['topic', 'description', 'coursename', 'firstname', 'lastname'] as $field) {
            if (!empty($data[$field]) && is_string($data[$field])) {
                $clean = $this->sanitize_stream_text($data[$field]);
                if ($clean !== $data[$field]) {
                    $before = trim(preg_replace('/\s+/u', ' ', $data[$field]) ?? $data[$field]);
                    $sanitized[] = $field . ': "' . $before . '" → "' . $clean . '"';
                }
                $data[$field] = $clean !== '' ? $clean : ('recording-' . time());
            }
        }

        // Hostname is required by Stream (allowlist / blocked hosts). Always send wwwroot.
        global $CFG;
        if (empty($data['hostname'])) {
            $data['hostname'] = (string) $CFG->wwwroot;
        }
        $data['hostname'] = rtrim((string) $data['hostname'], '/');

        // Do NOT force Content-Type: Moodle curl posts arrays as multipart/form-data.
        // A manual urlencoded Content-Type breaks parsing and can drop fields like hostname.
        $headers = [
                'Authorization: Bearer ' . $this->config->streamkey,
                'Accept: application/json',
        ];

        $options = [
                'CURLOPT_POST' => true,
                'CURLOPT_RETURNTRANSFER' => true,
                'CURLOPT_HTTP_VERSION' => CURL_HTTP_VERSION_1_1,
                'CURLOPT_HTTPHEADER' => $headers,
                // Stream may fetch Zoom media server-side; avoid hanging the Moodle task forever.
                'CURLOPT_CONNECTTIMEOUT' => 30,
                'CURLOPT_TIMEOUT' => 300,
        ];

        $started = microtime(true);
        $curl = new \curl();
        $jsonresult = $curl->post($url, $data, $options);

        $elapsed = round(microtime(true) - $started, 1);
        $info = $curl->get_info();
        $httpcode = (int) ($info['http_code'] ?? 0);
        $curlerror = trim((string) ($curl->error ?? ''));
        $raw = is_string($jsonresult) ? $jsonresult : '';
        $response = json_decode($raw);
        $responsearr = json_decode($raw, true);

        // Success: object with streamid, or bare numeric id.
        if (is_object($response) && isset($response->streamid) && $response->streamid) {
            return $response->streamid;
        }
        if (is_numeric($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        $apierror = $this->stream_extract_api_error_message($response, $responsearr, $raw);

        $context = [];
        if (!empty($data['topic'])) {
            $context[] = 'topic=' . $data['topic'];
        }
        if (!empty($data['email'])) {
            $context[] = 'email=' . $data['email'];
        }
        if (!empty($data['downloadurl'])) {
            $context[] = 'downloadurl=' . $data['downloadurl'];
        }

        $requestdomain = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $blockednote = '';
        if (stripos($curlerror, 'blocked') !== false || stripos($raw, 'blocked') !== false) {
            $blockednote = ' blocked_url=' . $url
                    . ($requestdomain !== '' ? ' blocked_domain=' . $requestdomain : '');
        }

        if ($sanitized) {
            mtrace('Task: Sanitized ' . implode(' | ', $sanitized));
        }
        mtrace('Task: Calling Stream API ' . $url
                . ' hostname=' . $data['hostname']
                . ' fields=' . implode(',', array_keys($data))
                . ' responded in ' . $elapsed . 's');
        mtrace('Task: error can\'t upload video to stream'
                . $blockednote
                . ' request_url=' . $url
                . ($requestdomain !== '' ? ' domain=' . $requestdomain : '')
                . ' http=' . $httpcode
                . ($curlerror !== '' ? ' curl_error=' . $curlerror : '')
                . ($context ? ' [' . implode(', ', $context) . ']' : ''));
        mtrace('Task: stream API error message: ' . $apierror);
        mtrace('Task: stream API raw response: ' . ($raw !== '' ? $raw : '(empty)'));

        return false;
    }

    /**
     * Build a clear Stream API error text from decoded response / raw body.
     *
     * @param mixed $response json_decode object/array/null
     * @param mixed $responsearr json_decode(..., true)
     * @param string $raw Raw HTTP body from Stream
     * @return string
     */
    private function stream_extract_api_error_message($response, $responsearr, string $raw): string {
        $raw = (string) $raw;

        $candidates = [];
        if (is_object($response)) {
            $candidates[] = $response;
        }
        if (is_array($responsearr) && $responsearr !== [] && array_keys($responsearr) !== range(0, count($responsearr) - 1)) {
            // Associative object payload, e.g. {"error":true,"message":"..."}.
            $candidates[] = (object) $responsearr;
        }
        if (is_array($responsearr) && isset($responsearr[0]) && (is_array($responsearr[0]) || is_object($responsearr[0]))) {
            $candidates[] = (object) $responsearr[0];
        }

        foreach ($candidates as $obj) {
            if (!is_object($obj)) {
                continue;
            }
            foreach (['message', 'error_message', 'errmsg', 'exception', 'detail', 'details', 'error'] as $key) {
                if (!isset($obj->$key)) {
                    continue;
                }
                $val = $obj->$key;
                if (is_bool($val)) {
                    continue;
                }
                if (is_scalar($val) && trim((string) $val) !== '') {
                    $msg = trim((string) $val);
                    if (!empty($obj->errorcode)) {
                        $msg .= ' (errorcode=' . $obj->errorcode . ')';
                    }
                    return $msg;
                }
            }
        }

        // Legacy bug on Stream: valid auth but no streamid → bare [].
        if (trim($raw) === '[]' || $responsearr === []) {
            return 'Stream API returned empty result [] (no streamid and no message). '
                    . 'Usually: user could not be resolved for the recording email, '
                    . 'video insert failed, or hostname blocked — deploy updated webservice/api.php.';
        }

        if ($raw === '') {
            return '(empty response body)';
        }

        return $raw;
    }

    /**
     * Retrieves the category tree for a given category ID.
     *
     * @param int $categoryid The category ID.
     * @param array $tree The category tree (default empty array).
     * @return string The category tree in JSON format.
     */
    public function get_category_tree($categoryid, $tree = []) {
        global $DB;

        $tmp = $DB->get_record('course_categories', ['id' => $categoryid]);
        if ($tmp) {
            $tree[] = $tmp->name;
            return $this->get_category_tree($tmp->parent, $tree);
        }

        return json_encode($tree);
    }

    /**
     * Fetches the sesskey for the current logged-in user and redirects them to the Stream URL.
     *
     * This method sends the user's information via a POST request to the Stream API
     * to retrieve a sesskey. If the sesskey is valid, the user is redirected to the
     * configured Stream URL with the sesskey as a parameter. Otherwise, a coding exception
     * is thrown.
     *
     * @param string $redirect The redirect URL.
     *
     * @throws coding_exception If the sesskey is not valid.
     */
    public function stream_login($redirect = '') {
        global $DB, $USER;

        $url = $this->config->streamurl . '/webservice/api/v4';
        $headers = [
                'Authorization: Bearer ' . $this->config->streamkey,
                'Accept: application/json',
        ];

        $options = [
                'CURLOPT_POST' => true,
                'CURLOPT_RETURNTRANSFER' => true,
                'CURLOPT_HTTP_VERSION' => CURL_HTTP_VERSION_1_1,
                'CURLOPT_HTTPHEADER' => $headers,
        ];

        $user = $DB->get_record('user', ['id' => $USER->id]);
        $user = (array) $user;

        $curl = new \curl();
        $response = $curl->post($url, $user, $options);
        $response = json_decode($response);

        if ($response->sesskey) {
            redirect(new moodle_url($this->config->streamurl, ['sesskey' => $response->sesskey, 'redirect' => $redirect]));
        } else {
            throw new coding_exception('sesskey not valid.');
        }
    }

    /**
     * Converts a snake_case string to CamelCase.
     *
     * This function takes a string formatted in snake_case (with underscores)
     * and converts it to CamelCase by removing the underscores and capitalizing
     * the first letter of each subsequent word.
     *
     * @param string $string The input string in snake_case format.
     * @return string The converted string in CamelCase format.
     */
    public function convert_camel_case($string) {

        // Replace underscores with spaces.
        $stringwithspaces = str_replace('_', ' ', $string);

        // Capitalize the first letter of the string.
        $readablestring = ucfirst($stringwithspaces);

        return $readablestring;
    }

    /**
     * Call Stream user-videos API (one batch).
     *
     * @param string $email User email on Stream (required by API).
     * @param int $limit 1–100
     * @param int $offset Pagination offset
     * @return array{error:bool,message:string,videos:array,total?:int}
     */
    public function call_user_videos_api(string $email, int $limit = 50, int $offset = 0): array {
        $streamurl = rtrim((string) ($this->config->streamurl ?? ''), '/');
        $streamkey = (string) ($this->config->streamkey ?? '');
        if ($streamurl === '' || $streamkey === '') {
            return ['error' => true, 'message' => 'missingconfig', 'videos' => [], 'total' => 0];
        }
        if (trim($email) === '') {
            return ['error' => true, 'message' => 'noemail', 'videos' => [], 'total' => 0];
        }

        $limit = min(100, max(1, $limit));
        $offset = max(0, $offset);
        $endpoint = $streamurl . '/webservice/api/user-videos';

        $headers = [
                'Authorization: Bearer ' . $streamkey,
                'Accept: application/json',
        ];
        $options = [
                'CURLOPT_POST' => true,
                'CURLOPT_RETURNTRANSFER' => true,
                'CURLOPT_HTTPHEADER' => $headers,
        ];

        $curl = new \curl();
        $raw = $curl->post($endpoint, [
                'email' => $email,
                'limit' => $limit,
                'offset' => $offset,
        ], $options);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['error' => true, 'message' => 'invalidjson', 'videos' => [], 'total' => 0];
        }
        if (!empty($decoded['error'])) {
            $msg = trim((string) ($decoded['message'] ?? ''));
            return ['error' => true, 'message' => $msg !== '' ? $msg : 'apierror', 'videos' => [], 'total' => 0];
        }

        $videos = $decoded['videos'] ?? [];
        if (!is_array($videos)) {
            $videos = [];
        }
        $total = isset($decoded['total']) ? (int) $decoded['total'] : count($videos);

        return [
                'error' => false,
                'message' => (string) ($decoded['message'] ?? ''),
                'videos' => $videos,
                'total' => $total,
        ];
    }

    /**
     * Fetch all batches from user-videos and keep only entries with subtitles (has_subtitles).
     *
     * @param string $email Moodle user email sent to Stream
     * @return array{error:bool,message:string,videos:array<int,array>}
     */
    public function collect_user_subtitled_videos(string $email): array {
        $subtitled = [];
        $offset = 0;
        $batch = 100;
        $maxiterations = 100;

        for ($i = 0; $i < $maxiterations; $i++) {
            $resp = $this->call_user_videos_api($email, $batch, $offset);
            if ($resp['error']) {
                return ['error' => true, 'message' => $resp['message'], 'videos' => []];
            }
            foreach ($resp['videos'] as $v) {
                if (is_array($v) && !empty($v['has_subtitles'])) {
                    $subtitled[] = $v;
                }
            }
            if (count($resp['videos']) < $batch) {
                break;
            }
            $offset += $batch;
        }

        return ['error' => false, 'message' => '', 'videos' => $subtitled];
    }

    /**
     * Generate study questions from video subtitles via Stream API.
     *
     * @param int $videoid Stream video id
     * @param int $count Number of questions (1–20)
     * @param string $qtypekey moodle-like key: multichoice | shortanswer | truefalse
     * @return array{error:bool,message?:string,payload?:array}
     */
    public function call_video_subtitle_questions_api(int $videoid, int $count, string $qtypekey): array {
        $streamurl = rtrim((string) ($this->config->streamurl ?? ''), '/');
        $streamkey = (string) ($this->config->streamkey ?? '');
        if ($streamurl === '' || $streamkey === '') {
            return ['error' => true, 'message' => 'missingconfig'];
        }
        if ($videoid < 1) {
            return ['error' => true, 'message' => 'invalidvideoid'];
        }

        $count = min(20, max(1, $count));

        $map = [
                'multichoice' => 'multichoice',
                'shortanswer' => 'short_answer',
                'truefalse' => 'true_false',
        ];
        $questiontype = $map[$qtypekey] ?? 'multichoice';

        $endpoint = $streamurl . '/webservice/api/video-subtitle-questions';

        $headers = [
                'Authorization: Bearer ' . $streamkey,
                'Accept: application/json',
        ];
        $options = [
                'CURLOPT_POST' => true,
                'CURLOPT_RETURNTRANSFER' => true,
                'CURLOPT_HTTPHEADER' => $headers,
        ];

        $curl = new \curl();
        $raw = $curl->post($endpoint, [
                'videoid' => $videoid,
                'count' => $count,
                'question_type' => $questiontype,
        ], $options);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['error' => true, 'message' => 'invalidjson'];
        }
        if (!empty($decoded['error'])) {
            $msg = trim((string) ($decoded['message'] ?? ''));
            return ['error' => true, 'message' => $msg !== '' ? $msg : 'apierror'];
        }

        return ['error' => false, 'payload' => $decoded];
    }

    /** @var string Legacy recordings table from local_zoom_integration. */
    public const LEGACY_ZOOM_REC_TABLE = 'local_zoom_integration_rec';

    /** @var string Legacy plugin component for settings migration. */
    public const LEGACY_ZOOM_PLUGIN = 'local_zoom_integration';

    /**
     * Column names copied from legacy local_zoom_integration_rec into local_stream_rec.
     *
     * @return string[]
     */
    public static function migrate_legacy_recording_fields(): array {
        return [
                'topic', 'email', 'dept', 'starttime', 'endtime', 'duration', 'participants',
                'meetingid', 'recordingid', 'timecreated', 'visible', 'embedded', 'course',
                'status', 'tries', 'views', 'streamid', 'meetingdata', 'recordingdata',
                'moduleid', 'fileid',
        ];
    }

    /**
     * Whether the legacy recordings table still exists.
     *
     * @return bool
     */
    public function legacy_zoom_rec_table_exists(): bool {
        global $DB;
        return $DB->get_manager()->table_exists(new \xmldb_table(self::LEGACY_ZOOM_REC_TABLE));
    }

    /**
     * Map one legacy row to a local_stream_rec insert/update object.
     *
     * @param \stdClass $legacy Row from local_zoom_integration_rec.
     * @return \stdClass|null Null when recordingid is empty.
     */
    public function migrate_legacy_zoom_prepare_record(\stdClass $legacy): ?\stdClass {
        $recordingid = isset($legacy->recordingid) ? trim((string) $legacy->recordingid) : '';
        if ($recordingid === '') {
            return null;
        }

        $record = new \stdClass();
        foreach (self::migrate_legacy_recording_fields() as $field) {
            if (property_exists($legacy, $field)) {
                $record->$field = $legacy->$field;
            }
        }
        $record->recordingid = $recordingid;

        if (!property_exists($record, 'embedded_at')) {
            $record->embedded_at = 0;
        }
        if (!property_exists($record, 'zoom_cloud_deleted')) {
            $record->zoom_cloud_deleted = 0;
        }

        return $record;
    }

    /**
     * Migrate settings and/or recordings from local_zoom_integration to local_stream.
     *
     * @param array $options {
     *     @type bool $migrateconfig Migrate plugin config (default true).
     *     @type bool $migraterecords Migrate recording rows (default true).
     *     @type bool $dryrun No writes (default false).
     *     @type bool $updateexisting Update rows that already exist by recordingid (default false).
     *     @type int|null $limit Max legacy rows to process (default null = all).
     *     @type callable|null $log function(string $msg): void
     * }
     * @return array{config_keys: int, inserted: int, updated: int, skipped: int, invalid: int, failed: int}
     */
    public function migrate_legacy_zoom_integration(array $options = []): array {
        global $DB;

        $migrateconfig = array_key_exists('migrateconfig', $options) ? (bool) $options['migrateconfig'] : true;
        $migraterecords = array_key_exists('migraterecords', $options) ? (bool) $options['migraterecords'] : true;
        $dryrun = !empty($options['dryrun']);
        $updateexisting = !empty($options['updateexisting']);
        $limit = isset($options['limit']) ? (int) $options['limit'] : null;
        $log = $options['log'] ?? function(string $msg): void {
            mtrace($msg);
        };

        $stats = [
                'config_keys' => 0,
                'inserted' => 0,
                'updated' => 0,
                'skipped' => 0,
                'invalid' => 0,
                'failed' => 0,
        ];

        if ($migrateconfig) {
            $configs = get_config(self::LEGACY_ZOOM_PLUGIN);
            if ($configs) {
                $configs = (array) $configs;
                foreach ($configs as $key => $value) {
                    // version/release belong to the old plugin. Copying them makes Moodle
                    // treat local_stream as not upgraded and settings.php is never loaded.
                    if (self::is_reserved_plugin_config_key((string) $key)) {
                        $log('Skip reserved config: ' . $key);
                        continue;
                    }
                    $stats['config_keys']++;
                    if (!$dryrun) {
                        set_config($key, $value, 'local_stream');
                    }
                    $log('Config: ' . $key);
                }
            } else {
                $log('No legacy plugin config (' . self::LEGACY_ZOOM_PLUGIN . ').');
            }
            if (!$dryrun && self::restore_plugin_version_if_code_matches()) {
                $log('Restored local_stream version from version.php.');
            }
        }

        if (!$migraterecords) {
            return $stats;
        }

        if (!$this->legacy_zoom_rec_table_exists()) {
            $log('Legacy table {' . self::LEGACY_ZOOM_REC_TABLE . '} does not exist.');
            return $stats;
        }

        $legacyrows = $DB->get_records(self::LEGACY_ZOOM_REC_TABLE, [], 'id ASC');
        if ($limit !== null && $limit > 0) {
            $legacyrows = array_slice($legacyrows, 0, $limit, true);
        }

        $log('Legacy rows to process: ' . count($legacyrows));

        foreach ($legacyrows as $legacy) {
            $prepared = $this->migrate_legacy_zoom_prepare_record($legacy);
            if ($prepared === null) {
                $stats['invalid']++;
                $log('Skip legacy id ' . $legacy->id . ': empty recordingid.');
                continue;
            }

            $record = $this->migrate_legacy_record_for_table($prepared);
            if (empty($record->recordingid)) {
                $stats['invalid']++;
                $log('Skip legacy id ' . $legacy->id . ': recordingid is not a column on local_stream_rec.');
                continue;
            }

            try {
                $existing = $DB->get_record('local_stream_rec', ['recordingid' => $record->recordingid]);
            } catch (\Throwable $e) {
                $stats['failed']++;
                $log('Failed lookup for recordingid ' . $record->recordingid . ': ' . $e->getMessage());
                continue;
            }
            if ($existing) {
                if (!$updateexisting) {
                    $stats['skipped']++;
                    $log('Skip (exists): recordingid ' . $record->recordingid);
                    continue;
                }
                $record->id = $existing->id;
                if (property_exists($existing, 'embedded_at')) {
                    $record->embedded_at = $existing->embedded_at;
                }
                if (property_exists($existing, 'zoom_cloud_deleted')) {
                    $record->zoom_cloud_deleted = $existing->zoom_cloud_deleted;
                }
                if ($dryrun) {
                    $stats['updated']++;
                    $log('[dry-run] Would update local_stream_rec id ' . $existing->id . ' <= legacy id ' . $legacy->id);
                    continue;
                }
                try {
                    $DB->update_record('local_stream_rec', $record);
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $log('Failed update local_stream_rec id ' . $existing->id . ': ' . $e->getMessage());
                    continue;
                }
                $stats['updated']++;
                $log('Updated local_stream_rec id ' . $existing->id . ' <= legacy id ' . $legacy->id);
                continue;
            }

            if ($dryrun) {
                $stats['inserted']++;
                $log('[dry-run] Would insert recordingid ' . $record->recordingid . ' (legacy id ' . $legacy->id . ')');
                continue;
            }

            try {
                $DB->insert_record('local_stream_rec', $record);
            } catch (\Throwable $e) {
                $stats['failed']++;
                $log('Failed insert recordingid ' . $record->recordingid . ': ' . $e->getMessage());
                continue;
            }
            $stats['inserted']++;
            $log('Inserted recordingid ' . $record->recordingid . ' (legacy id ' . $legacy->id . ')');
        }

        return $stats;
    }

    /**
     * Plugin config keys that must never be copied from another plugin.
     *
     * @param string $key
     * @return bool
     */
    public static function is_reserved_plugin_config_key(string $key): bool {
        return in_array($key, ['version', 'release', 'installrunning'], true);
    }

    /**
     * Put the local_stream version row back to version.php.
     *
     * Used when a legacy migration overwrote it. Only when Moodle is not waiting
     * for a real upgrade, so a pending schema upgrade is not skipped.
     *
     * @return bool True when the stored version was changed.
     */
    public static function restore_plugin_version_if_code_matches(): bool {
        global $CFG;

        if (moodle_needs_upgrading(false)) {
            return false;
        }

        $plugin = new \stdClass();
        require($CFG->dirroot . '/local/stream/version.php');
        $disk = (string) $plugin->version;
        $db = get_config('local_stream', 'version');
        if ($db === false || (string) $db === $disk) {
            return false;
        }

        set_config('version', $disk, 'local_stream');
        return true;
    }

    /**
     * Keep only columns that exist, and fill nulls that the table rejects.
     *
     * @param \stdClass $prepared
     * @return \stdClass
     */
    public function migrate_legacy_record_for_table(\stdClass $prepared): \stdClass {
        global $DB;

        $columns = $DB->get_columns('local_stream_rec');
        $record = new \stdClass();
        foreach ($prepared as $field => $value) {
            if (!isset($columns[$field])) {
                continue;
            }
            $record->$field = $this->migrate_legacy_column_value($columns[$field], $value);
        }
        foreach ($columns as $name => $column) {
            if ($name === 'id' || property_exists($record, $name)) {
                continue;
            }
            if (!empty($column->not_null) && empty($column->has_default)) {
                $record->$name = $this->migrate_legacy_column_value($column, null);
            }
        }
        return $record;
    }

    /**
     * Coerce a legacy value into something the column accepts.
     *
     * @param \database_column_info $column
     * @param mixed $value
     * @return mixed
     */
    private function migrate_legacy_column_value(\database_column_info $column, $value) {
        $numeric = $column->meta_type === 'I' || $column->meta_type === 'N';
        if ($value === null || $value === '') {
            if ($numeric) {
                return 0;
            }
            if (!empty($column->not_null)) {
                return '';
            }
            return null;
        }
        if ($numeric && !is_numeric($value)) {
            return 0;
        }
        return $value;
    }
}

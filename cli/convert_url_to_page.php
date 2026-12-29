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
 * CLI: replace old recording URL activities with regular page activities.
 *
 * Old embeds were placed in courses as mod_url. This script creates a page in
 * the same section, with the same name and a link to the recording, then
 * removes the URL activity.
 *
 * @package    local_stream
 * @copyright  2026 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/resourcelib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/local/stream/locallib.php');
require_once($CFG->dirroot . '/local/stream/classes/teams_link_sync.php');

list($options, $unrecognized) = cli_get_params(
        [
                'help' => false,
                'courseid' => 0,
                'dry-run' => false,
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
    $help = "Convert old recording URL activities in courses to regular page activities.

Only URL activities that are recording embeds are converted: linked from a
local_stream recording, named like a recording file, or pointing at a Teams,
SharePoint, Webex, Zoom, or Stream playback link. Other course URLs are left alone.

The new page keeps the URL name, section, visibility, and idnumber. Its content
is a link that opens the recording. The old URL activity is then deleted.
Recording rows that pointed at the URL are pointed at the new page.

Options:
--courseid=ID       Only this Moodle course. Default: every course.
-n, --dry-run       List conversions only; do not change courses
-h, --help          Show this help

Runs as the site admin user for capability checks.

Examples:
\$ php local/stream/cli/convert_url_to_page.php --dry-run
\$ php local/stream/cli/convert_url_to_page.php --courseid=764 --dry-run
\$ php local/stream/cli/convert_url_to_page.php --courseid=764
";

    echo $help;
    exit(0);
}

$courseid = (int) $options['courseid'];
if ($courseid < 0) {
    cli_error('Invalid --courseid.');
}
if ($courseid > 0 && !$DB->record_exists('course', ['id' => $courseid])) {
    cli_error('Course ' . $courseid . ' was not found.');
}

$dryrun = !empty($options['dry-run']);

\core\session\manager::set_user(get_admin());

global $DB;

if (!$DB->get_manager()->table_exists('url') || !$DB->get_manager()->table_exists('page')) {
    cli_error('Both mod_url and mod_page must be installed.');
}

$urlmodule = $DB->get_record('modules', ['name' => 'url'], 'id', MUST_EXIST);
$pagemodule = $DB->get_record('modules', ['name' => 'page'], 'id', MUST_EXIST);

$params = [];
$where = '1=1';
if ($courseid > 0) {
    $where = 'course = :course';
    $params['course'] = $courseid;
}
$urls = $DB->get_records_select('url', $where, $params, 'course ASC, id ASC');

$linked = [];
$recs = $DB->get_records_select('local_stream_rec', 'moduleid > 0', [], '', 'id, course, moduleid');
foreach ($recs as $rec) {
    $linked[(int) $rec->course . ':' . (int) $rec->moduleid] = (int) $rec->id;
    // Older rows stored the instance id without a reliable course match.
    $linked['0:' . (int) $rec->moduleid] = (int) $rec->id;
}

cli_writeln('Convert recording URL activities to pages' . ($dryrun ? ' (dry-run)' : '') . '.');
if ($courseid > 0) {
    cli_writeln('Limited to course #' . $courseid . '.');
}

$converted = 0;
$skipped = 0;
$failed = 0;
$touched = [];

foreach ($urls as $url) {
    $islinked = isset($linked[(int) $url->course . ':' . (int) $url->id])
            || isset($linked['0:' . (int) $url->id]);
    if (!$islinked && !local_stream_url_is_recording($url)) {
        $skipped++;
        continue;
    }

    $cm = $DB->get_record('course_modules', [
            'course' => $url->course,
            'module' => $urlmodule->id,
            'instance' => $url->id,
    ]);
    if (!$cm || !empty($cm->deletioninprogress)) {
        cli_writeln('url #' . $url->id . ' in course #' . $url->course . ' has no course module; skipped.');
        $failed++;
        continue;
    }

    $href = trim((string) $url->externalurl);
    if ($href === '') {
        cli_writeln('url cmid ' . $cm->id . ' has no link; skipped. ' . $url->name);
        $failed++;
        continue;
    }

    $section = $DB->get_record('course_sections', ['id' => $cm->section], 'id, section');
    $sectionnum = $section ? (int) $section->section : 0;
    cli_writeln('url cmid ' . $cm->id . ' course #' . $url->course
            . ' section ' . $sectionnum . ' -> page: ' . $url->name);

    if ($dryrun) {
        $converted++;
        continue;
    }

    $existingpage = local_stream_existing_recording_page($url, $pagemodule);
    if ($existingpage) {
        $pagecm = $existingpage;
        cli_writeln('  reusing page cmid ' . $pagecm->id);
    } else {
        $pagecm = local_stream_create_recording_page($url, $cm, $sectionnum, $href);
        if (!$pagecm) {
            cli_writeln('  failed to create the page; URL left in place.');
            $failed++;
            continue;
        }
    }

    if ((int) $pagecm->section !== (int) $cm->section) {
        $target = $DB->get_record('course_sections', ['id' => $cm->section]);
        if ($target) {
            moveto_module($pagecm, $target, $cm);
            $pagecm = $DB->get_record('course_modules', ['id' => $pagecm->id]);
        }
    }

    $page = $DB->get_record('page', ['id' => $pagecm->instance], 'id', IGNORE_MISSING);
    if ($page) {
        $DB->set_field('local_stream_rec', 'moduleid', $page->id, ['moduleid' => $url->id, 'course' => $url->course]);
        // Rows whose course was empty still pointed at this URL instance.
        $DB->execute(
                'UPDATE {local_stream_rec} SET moduleid = :pageid WHERE moduleid = :urlid AND (course = 0 OR course = :course)',
                ['pageid' => $page->id, 'urlid' => $url->id, 'course' => $url->course]
        );
    }

    course_delete_module($cm->id);
    $touched[(int) $url->course] = true;
    $converted++;
}

if (!$dryrun) {
    foreach (array_keys($touched) as $touchedcourse) {
        rebuild_course_cache($touchedcourse, true);
    }
}

cli_writeln('Done. Converted: ' . $converted . ', other URLs left: ' . $skipped . ', failed: ' . $failed . '.');
exit($failed > 0 ? 1 : 0);

/**
 * Whether this URL activity is an old recording embed.
 *
 * @param stdClass $url
 * @return bool
 */
function local_stream_url_is_recording(stdClass $url): bool {
    $idnumber = (string) ($url->idnumber ?? '');
    if (strpos($idnumber, 'meeting-') === 0) {
        return true;
    }

    $name = trim((string) ($url->name ?? ''));
    if (preg_match('/קורס\s*\d+/u', $name)
            || mb_strpos($name, 'הקלטת פגישה') !== false
            || preg_match('/\.(mp4|mov|webm|mkv|m4v)/iu', $name)) {
        return true;
    }

    $href = strtolower((string) ($url->externalurl ?? ''));
    if ($href === '') {
        return false;
    }
    foreach (['sharepoint', '1drv.ms', 'onedrive', 'teams.microsoft', 'webex.com', 'zoom.us', '/watch/'] as $needle) {
        if (strpos($href, $needle) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * A page already showing this recording, in the same course.
 *
 * @param stdClass $url
 * @param stdClass $pagemodule
 * @return stdClass|null course_modules row
 */
function local_stream_existing_recording_page(stdClass $url, stdClass $pagemodule): ?stdClass {
    global $DB;

    $pages = $DB->get_records('page', ['course' => $url->course], 'id ASC', 'id, course, name, content');
    $norm = \local_stream\teams_link_sync::normalize_link((string) $url->externalurl);
    foreach ($pages as $page) {
        $sameName = \local_stream\teams_link_sync::same_recording_name((string) $page->name, (string) $url->name);
        $hasLink = $norm !== '' && stripos((string) $page->content, $norm) !== false;
        if (!$sameName && !$hasLink) {
            continue;
        }
        $cm = $DB->get_record('course_modules', [
                'course' => $url->course,
                'module' => $pagemodule->id,
                'instance' => $page->id,
        ]);
        if ($cm && empty($cm->deletioninprogress)) {
            return $cm;
        }
    }
    return null;
}

/**
 * Create a regular page activity with a link to the recording.
 *
 * @param stdClass $url
 * @param stdClass $urlcm
 * @param int $sectionnum
 * @param string $href
 * @return stdClass|null course_modules row
 */
function local_stream_create_recording_page(stdClass $url, stdClass $urlcm, int $sectionnum, string $href): ?stdClass {
    global $DB;

    $safehref = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
    $content = '<p><a href="' . $safehref . '" target="_blank" rel="noopener">לחץ/י כאן לצפייה בהקלטה</a></p>';

    $module = new stdClass();
    $module->course = (int) $url->course;
    $module->modulename = 'page';
    $module->section = $sectionnum;
    $module->name = (string) $url->name !== '' ? (string) $url->name : 'Recording';
    $module->intro = (string) ($url->intro ?? '');
    $module->introformat = (int) ($url->introformat ?? FORMAT_HTML);
    $module->content = $content;
    $module->contentformat = FORMAT_HTML;
    $module->display = RESOURCELIB_DISPLAY_OPEN;
    $module->printintro = 0;
    $module->printlastmodified = 0;
    $module->visible = (int) $urlcm->visible;
    $module->visibleoncoursepage = (int) $urlcm->visibleoncoursepage;
    $module->idnumber = (string) $urlcm->idnumber;
    $module->groupmode = (int) $urlcm->groupmode;
    $module->groupingid = (int) $urlcm->groupingid;
    if (!empty($urlcm->availability)) {
        $module->availability = $urlcm->availability;
    }

    try {
        $created = create_module($module);
    } catch (Exception $e) {
        cli_writeln('  ' . $e->getMessage());
        return null;
    }

    $cmid = !empty($created->coursemodule) ? (int) $created->coursemodule : 0;
    if ($cmid < 1) {
        return null;
    }
    return $DB->get_record('course_modules', ['id' => $cmid]) ?: null;
}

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
 * CLI: move recording links into the course section named in the file.
 *
 * A Teams file is expected to start with "קורס {id}, {section name}, ...".
 * When the comma after the section name is missing, the link was left outside
 * that section. This script matches the file name against the section names
 * that already exist in the course and moves the link.
 *
 * @package    local_stream
 * @copyright  2026 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/local/stream/locallib.php');
require_once($CFG->dirroot . '/local/stream/classes/teams_link_sync.php');
require_once($CFG->dirroot . '/local/stream/classes/recording_sections.php');
require_once($CFG->dirroot . '/local/stream/classes/embed_recording_helper.php');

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
    $help = "Move recording links into the course section named in each file.

The file name should be: קורס {course id}, {section name}, {meeting name}
When the comma after the section name is missing, the section is taken up to
the word הקלטות and matched to a section in the course.

URL activities and page activities (mod/page/view.php) are both moved.
A second copy of the same recording (another page, URL, or a Teams copy of the same meeting) is removed.

Options:
--courseid=ID       Moodle course id (required)
-n, --dry-run       List moves only; do not change the course
-h, --help          Show this help

Runs as the site admin user for capability checks.

Examples:
\$ php local/stream/cli/reorder_recording_sections.php --courseid=764 --dry-run
\$ php local/stream/cli/reorder_recording_sections.php --courseid=764
";

    echo $help;
    exit(0);
}

$courseid = (int) $options['courseid'];
if ($courseid < 1) {
    cli_error('Pass --courseid=ID of the Moodle course to reorder.');
}

$dryrun = !empty($options['dry-run']);

\core\session\manager::set_user(get_admin());

$helpobj = new local_stream_help();
global $DB;

$course = $DB->get_record('course', ['id' => $courseid], 'id, fullname', IGNORE_MISSING);
if (!$course) {
    cli_error('Course ' . $courseid . ' was not found.');
}

$topiclike = $DB->sql_like('topic', ':topic', false);
$select = '(course = :course OR ' . $topiclike . ')
       AND status NOT IN (:deleted, :invalid)';
$params = [
        'course' => $courseid,
        'topic' => $DB->sql_like_escape('קורס ' . $courseid) . '%',
        'deleted' => local_stream_help::MEETING_STATUS_DELETED,
        'invalid' => local_stream_help::MEETING_STATUS_INVALID,
];
$recordings = $DB->get_records_select('local_stream_rec', $select, $params, 'starttime ASC, id ASC');

cli_writeln('Reorder recording links in course #' . $courseid
        . ' ' . $course->fullname
        . ($dryrun ? ' (dry-run)' : '') . '.');
cli_writeln('Recordings: ' . count($recordings) . '.');
$sectionrows = $DB->get_records('course_sections', ['course' => $courseid], 'section ASC', 'id, section, name');
$sectionlabel = [];
foreach ($sectionrows as $sectionrow) {
    $label = trim((string) ($sectionrow->name ?? ''));
    if ($label !== '') {
        $sectionlabel[] = $label;
    }
}
cli_writeln('Sections: ' . ($sectionlabel ? implode(' | ', $sectionlabel) : '(none named)'));

$moved = 0;
$already = 0;
$skipped = 0;
$removed = 0;
$handledcms = [];

foreach ($recordings as $rec) {
    $rec->course = $courseid;
    $topic = (string) ($rec->topic ?? '');
    $sectionname = \local_stream\recording_sections::for_topic($courseid, $topic);
    if ($sectionname === '') {
        cli_writeln('#' . $rec->id . ' no matching section: ' . $topic);
        $skipped++;
        continue;
    }

    $section = $DB->get_record('course_sections', ['course' => $courseid, 'name' => $sectionname]);
    if (!$section) {
        cli_writeln('#' . $rec->id . ' section not found: ' . $sectionname);
        $skipped++;
        continue;
    }

    $activity = \local_stream\teams_link_sync::find_existing_stream($helpobj, $rec);
    if (!$activity || empty($activity->modname)) {
        if ((int) $rec->status !== local_stream_help::MEETING_STATUS_READY) {
            cli_writeln('#' . $rec->id . ' no course link yet, and it is not ready; section would be '
                    . $sectionname);
            $skipped++;
            continue;
        }
        cli_writeln('#' . $rec->id . ' create link in "' . $sectionname . '"');
        if (!$dryrun) {
            $streammodule = $DB->get_record('modules', ['name' => 'stream']);
            if (!$streammodule) {
                $streammodule = (object) ['id' => 0, 'name' => 'stream'];
            }
            $platformmodule = null;
            if ((int) $helpobj->config->platform === local_stream_help::PLATFORM_TEAMS) {
                $platformmodule = $DB->get_record('modules', ['name' => 'msteams']) ?: null;
            }
            \local_stream\embed_recording_helper::process_single(
                    $helpobj,
                    $rec,
                    $streammodule,
                    $platformmodule,
                    false,
                    false,
                    static function(string $msg): void {
                        cli_writeln($msg);
                    }
            );
        }
        $moved++;
        continue;
    }

    $module = $DB->get_record('modules', ['name' => $activity->modname], 'id', IGNORE_MISSING);
    if (!$module) {
        cli_writeln('#' . $rec->id . ' module type ' . $activity->modname . ' is not installed.');
        $skipped++;
        continue;
    }

    $cm = $DB->get_record('course_modules', [
            'course' => $courseid,
            'module' => $module->id,
            'instance' => $activity->id,
    ]);
    if (!$cm) {
        cli_writeln('#' . $rec->id . ' activity ' . $activity->modname . ' #' . $activity->id
                . ' is not in course #' . $courseid . '.');
        $skipped++;
        continue;
    }

    $handledcms[(int) $cm->id] = true;
    if ((int) $cm->section === (int) $section->id) {
        $already++;
        continue;
    }

    $from = $DB->get_record('course_sections', ['id' => $cm->section], 'id, name, section');
    $fromname = $from && trim((string) $from->name) !== '' ? $from->name : ('section ' . ($from->section ?? '?'));
    cli_writeln('#' . $rec->id . ' ' . $activity->modname . ' #' . $activity->id
            . ' move from "' . $fromname . '" to "' . $sectionname . '"');

    if ($dryrun) {
        $moved++;
        continue;
    }

    moveto_module($cm, $section);
    $moved++;
}

// Recording links that were added as page activities, not only as URL activities.
if ($DB->get_manager()->table_exists('page')) {
    $pagemodule = $DB->get_record('modules', ['name' => 'page'], 'id');
    $pages = $DB->get_records('page', ['course' => $courseid], 'id ASC', 'id, course, name');
    foreach ($pages as $page) {
        $name = trim((string) $page->name);
        $isrecording = preg_match('/קורס\s*' . $courseid . '/u', $name)
                || mb_strpos($name, 'הקלטת פגישה') !== false
                || preg_match('/\.(mp4|mov|webm|mkv|m4v)/iu', $name);
        if (!$isrecording) {
            continue;
        }
        $sectionname = \local_stream\recording_sections::for_topic($courseid, $name);
        if ($sectionname === '') {
            cli_writeln('page #' . $page->id . ' no matching section: ' . $name);
            $skipped++;
            continue;
        }
        $section = $DB->get_record('course_sections', ['course' => $courseid, 'name' => $sectionname]);
        if (!$section || !$pagemodule) {
            cli_writeln('page #' . $page->id . ' section not found: ' . $sectionname);
            $skipped++;
            continue;
        }
        $cm = $DB->get_record('course_modules', [
                'course' => $courseid,
                'module' => $pagemodule->id,
                'instance' => $page->id,
        ]);
        if (!$cm) {
            cli_writeln('page #' . $page->id . ' has no course module.');
            $skipped++;
            continue;
        }
        if (!empty($handledcms[(int) $cm->id])) {
            continue;
        }
        if ((int) $cm->section === (int) $section->id) {
            $already++;
            continue;
        }
        $from = $DB->get_record('course_sections', ['id' => $cm->section], 'id, name, section');
        $fromname = $from && trim((string) $from->name) !== '' ? $from->name : ('section ' . ($from->section ?? '?'));
        cli_writeln('page cmid ' . $cm->id . ' move from "' . $fromname . '" to "' . $sectionname . '"');
        if ($dryrun) {
            $moved++;
            continue;
        }
        moveto_module($cm, $section);
        $moved++;
    }
}

// Same recording linked more than once: keep one activity and drop the copies.
$copies = [];
$modulenames = ['url' => 'name', 'page' => 'name', 'stream' => 'name'];
foreach ($modulenames as $modname => $namefield) {
    if (!$DB->get_manager()->table_exists($modname)) {
        continue;
    }
    $moduletype = $DB->get_record('modules', ['name' => $modname], 'id');
    if (!$moduletype) {
        continue;
    }
    $rows = $DB->get_records($modname, ['course' => $courseid], 'id ASC', 'id, course, ' . $namefield);
    foreach ($rows as $row) {
        $name = trim((string) ($row->{$namefield} ?? ''));
        $isrecording = preg_match('/קורס\s*' . $courseid . '/u', $name)
                || mb_strpos($name, 'הקלטת פגישה') !== false
                || preg_match('/\.(mp4|mov|webm|mkv|m4v)/iu', $name);
        if (!$isrecording) {
            continue;
        }
        $key = \local_stream\recording_sections::duplicate_key($name);
        if ($key === '') {
            continue;
        }
        $cm = $DB->get_record('course_modules', [
                'course' => $courseid,
                'module' => $moduletype->id,
                'instance' => $row->id,
        ]);
        if (!$cm) {
            continue;
        }
        $copies[$key][] = [
                'cmid' => (int) $cm->id,
                'modname' => $modname,
                'instance' => (int) $row->id,
                'name' => $name,
        ];
    }
}

$rank = ['url' => 0, 'page' => 1, 'stream' => 2];
foreach ($copies as $key => $items) {
    if (count($items) < 2) {
        continue;
    }
    usort($items, static function(array $a, array $b) use ($rank): int {
        $ra = $rank[$a['modname']] ?? 9;
        $rb = $rank[$b['modname']] ?? 9;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        return $a['cmid'] <=> $b['cmid'];
    });
    $keep = array_shift($items);
    foreach ($items as $dup) {
        cli_writeln('duplicate ' . $dup['modname'] . ' cmid ' . $dup['cmid']
                . ' removed; keeping ' . $keep['modname'] . ' cmid ' . $keep['cmid']);
        $removed++;
        if ($dryrun) {
            continue;
        }
        course_delete_module($dup['cmid']);
    }
}

$recgroups = [];
foreach ($recordings as $rec) {
    $key = \local_stream\recording_sections::duplicate_key((string) ($rec->topic ?? ''));
    if ($key === '') {
        continue;
    }
    $recgroups[$key][] = $rec;
}
foreach ($recgroups as $recs) {
    if (count($recs) < 2) {
        continue;
    }
    $keep = $recs[0];
    foreach (array_slice($recs, 1) as $dup) {
        if ((int) $dup->embedded === 5) {
            continue;
        }
        cli_writeln('#' . $dup->id . ' duplicate recording of #' . $keep->id . ', left out of future embeds');
        if (!$dryrun) {
            $update = new stdClass();
            $update->id = $dup->id;
            $update->embedded = 5;
            $DB->update_record('local_stream_rec', $update);
        }
    }
}

if (!$dryrun && ($moved > 0 || $removed > 0)) {
    rebuild_course_cache($courseid, true);
}

cli_writeln('Done. Moved: ' . $moved . ', already in section: ' . $already
        . ', skipped: ' . $skipped . ', duplicates removed: ' . $removed . '.');
exit(0);

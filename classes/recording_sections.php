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
 * Match a recording name to a course section.
 *
 * Teams file names are expected to start with "קורס {id}, {section}, ...".
 * When the comma after the section name is missing, the longest section name
 * that is still a prefix of the file name is used.
 *
 * @package    local_stream
 * @copyright  2026 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stream;

defined('MOODLE_INTERNAL') || die();

/**
 * Section lookup for recording file names.
 */
class recording_sections {

    /** @var array<int, string[]> */
    private static $names = [];

    /**
     * Section name in this course that the recording file name belongs to.
     *
     * @param int $courseid
     * @param string $topic
     * @return string Empty when no section name matches
     */
    public static function for_topic(int $courseid, string $topic): string {
        if ($courseid < 1) {
            return '';
        }
        return self::match($courseid, $topic, self::section_names($courseid));
    }

    /**
     * @param int $courseid
     * @param string $topic
     * @param string[] $sectionnames Names as stored on the course
     * @return string
     */
    public static function match(int $courseid, string $topic, array $sectionnames): string {
        $rest = self::normalize($topic);
        $rest = preg_replace('/\.(mp4|mov|webm|mkv|m4v)$/iu', '', $rest);
        $prefix = '/^קורס\s+' . $courseid . '\s*,\s*/u';
        if (preg_match($prefix, $rest)) {
            $rest = (string) preg_replace($prefix, '', $rest, 1);
        }
        $rest = self::normalize($rest);
        if ($rest === '') {
            return '';
        }

        $best = '';
        $bestlen = 0;
        foreach ($sectionnames as $original) {
            $original = trim((string) $original);
            $name = self::normalize($original);
            $length = mb_strlen($name);
            if ($length < 2 || $length <= $bestlen || $length > mb_strlen($rest)) {
                continue;
            }
            if (mb_strpos($rest, $name) !== 0) {
                continue;
            }
            $next = mb_substr($rest, $length, 1);
            if ($next !== '' && !preg_match('/^[\s,.\-–—]/u', $next)) {
                continue;
            }
            $best = $original;
            $bestlen = $length;
        }

        return $best;
    }

    /**
     * @param int $courseid
     * @return string[]
     */
    private static function section_names(int $courseid): array {
        if (isset(self::$names[$courseid])) {
            return self::$names[$courseid];
        }

        global $DB;
        $sections = $DB->get_records('course_sections', ['course' => $courseid], 'section ASC', 'id, name');
        $names = [];
        foreach ($sections as $section) {
            $name = trim((string) ($section->name ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
        self::$names[$courseid] = $names;
        return $names;
    }

    /**
     * @param string $value
     * @return string
     */
    private static function normalize(string $value): string {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8');
        $value = str_replace(["\xC2\xA0", '׳'], [' ', "'"], $value);
        $value = preg_replace('/\s+/u', ' ', trim($value));
        return $value;
    }
}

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
 * Teams file names are expected to start with "קורס {id}, {section}, {meeting}".
 * When the comma after the section name is missing, the section is the part of
 * the file name up to "הקלטות", matched against the course sections. A missing
 * י (פזיולוגיה / פיזיולוגיה) still matches.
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
        $rest = self::remainder($courseid, $topic);
        if ($rest === '') {
            return '';
        }

        $exact = self::longest_prefix($rest, $sectionnames, false);
        if ($exact !== '') {
            return $exact;
        }

        // "קורס 764, אנטומיה ופזיולוגיה הקלטות דר' ..." has no comma after the
        // section. The section title runs through the word הקלטות.
        if (preg_match('/^(.*?הקלטות)/u', $rest, $matches)) {
            $bytitle = self::closest_title($matches[1], $sectionnames);
            if ($bytitle !== '') {
                return $bytitle;
            }
        }

        return self::longest_prefix($rest, $sectionnames, true);
    }

    /**
     * Key for the same recording file, ignoring a Teams " (1)" copy and a trailing display date.
     *
     * Different meeting timestamps stay different keys.
     *
     * @param string $name Activity name or file name
     * @return string
     */
    public static function duplicate_key(string $name): string {
        $name = self::normalize($name);
        $name = (string) preg_replace('/\s*\([^)]{6,160}\)\s*$/u', '', $name);
        $name = (string) preg_replace('/\.(mp4|mov|webm|mkv|m4v)$/iu', '', $name);
        $name = (string) preg_replace('/\s*\(\d+\)\s*$/u', '', $name);
        $name = self::normalize($name);
        if ($name === '' || mb_strlen($name) < 12) {
            return '';
        }
        return mb_strtolower($name);
    }

    /**
     * Text after "קורס {id}", with or without the comma that should follow the id.
     *
     * @param int $courseid
     * @param string $topic
     * @return string
     */
    private static function remainder(int $courseid, string $topic): string {
        $rest = self::normalize($topic);
        $rest = (string) preg_replace('/\.(mp4|mov|webm|mkv|m4v)$/iu', '', $rest);
        $prefix = '/^קורס\s+' . $courseid . '\s*,?\s*/u';
        if (preg_match($prefix, $rest)) {
            $rest = (string) preg_replace($prefix, '', $rest, 1);
        }
        return self::normalize($rest);
    }

    /**
     * Longest section name that the file name still starts with.
     *
     * @param string $rest
     * @param string[] $sectionnames
     * @param bool $folded Ignore י and spaces, for פזיולוגיה / פיזיולוגיה.
     * @return string
     */
    private static function longest_prefix(string $rest, array $sectionnames, bool $folded): string {
        $haystack = $folded ? self::fold($rest) : $rest;
        $best = '';
        $bestlen = 0;
        foreach ($sectionnames as $original) {
            $original = trim((string) $original);
            $name = self::normalize($original);
            $needle = $folded ? self::fold($name) : $name;
            $length = mb_strlen($needle);
            $minimum = $folded ? 8 : 2;
            if ($original === '' || $length < $minimum || $length <= $bestlen || $length > mb_strlen($haystack)) {
                continue;
            }
            if (mb_strpos($haystack, $needle) !== 0) {
                continue;
            }
            if (!$folded) {
                $next = mb_substr($haystack, $length, 1);
                if ($next !== '' && !preg_match('/^[\s,.\-–—]/u', $next)) {
                    continue;
                }
            }
            $best = $original;
            $bestlen = $length;
        }
        return $best;
    }

    /**
     * Section whose name is the same unit title, allowing a missing י.
     *
     * @param string $title Text through the word הקלטות
     * @param string[] $sectionnames
     * @return string
     */
    private static function closest_title(string $title, array $sectionnames): string {
        $wanted = self::fold($title);
        if (mb_strlen($wanted) < 8) {
            return '';
        }
        $best = '';
        $bestlen = 0;
        foreach ($sectionnames as $original) {
            $original = trim((string) $original);
            $needle = self::fold(self::normalize($original));
            $length = mb_strlen($needle);
            if ($length < 8) {
                continue;
            }
            $shorter = min($length, mb_strlen($wanted));
            $longer = max($length, mb_strlen($wanted));
            if ($shorter / $longer < 0.75) {
                continue;
            }
            $prefix = mb_substr($wanted, 0, $length) === $needle
                    || mb_substr($needle, 0, mb_strlen($wanted)) === $wanted;
            if (!$prefix || $length <= $bestlen) {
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
        $value = preg_replace('/\p{Cf}/u', '', $value);
        $value = str_replace(
                ["\xC2\xA0", '׳', '′', '‘', '’', '`', '´'],
                [' ', "'", "'", "'", "'", "'", "'"],
                $value
        );
        $value = preg_replace('/^\d+\s*[.\-]\s*/u', '', $value);
        $value = preg_replace('/\s+/u', ' ', trim($value));
        return $value;
    }

    /**
     * Comparison key: spaces and י are ignored so a missing letter still matches.
     *
     * @param string $value
     * @return string
     */
    private static function fold(string $value): string {
        $value = self::normalize($value);
        $value = str_replace(['י', "'", '"', '-', '–', '—', ',', '.'], '', $value);
        $value = preg_replace('/\s+/u', '', $value);
        return $value;
    }
}

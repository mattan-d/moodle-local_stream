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

namespace local_stream;

use core\hook\output\before_footer_html_generation;

/**
 * Hook callbacks for local_stream.
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * On quiz view / edit pages, inject a button beside core “Add question”.
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        self::quiz_question_button();
    }

    /**
     * Inject the quiz button. Safe to call from the legacy lib.php callback.
     */
    public static function quiz_question_button(): void {
        global $PAGE;

        $allowedpagetypes = ['mod-quiz-view', 'mod-quiz-edit'];
        if (!in_array($PAGE->pagetype, $allowedpagetypes, true)) {
            return;
        }

        $url = local_stream_quiz_question_from_video_url();
        if ($url === null) {
            return;
        }

        // js_call_amd: each array element is a separate JS argument (not one config object).
        $PAGE->requires->js_call_amd('local_stream/quiz_view_button', 'init', [
                $url->out(false),
                get_string('addquestionfromrecording', 'local_stream'),
        ]);
    }
}

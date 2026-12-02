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
 * local_stream upgrade
 *
 * @package    local_stream
 * @copyright  2023 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade between versions.
 *
 * @param int $oldversion Version we are starting from.
 * @return bool    True on success, false on failure.
 */
function xmldb_local_stream_upgrade($oldversion) {
    global $CFG, $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2024060700) {
        $table = new xmldb_table('local_stream_rec');
        $field = new xmldb_field('email', XMLDB_TYPE_CHAR, '64', null, null, null, null);

        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_notnull($table, $field);
        }

        upgrade_plugin_savepoint(true, 2024060700, 'local', 'stream');
    }

    if ($oldversion < 2025022000) {
        $table = new xmldb_table('local_stream_cc');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('meetingid', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, null);
        $table->add_field('uuid', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, null);
        $table->add_field('downloadurl', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('uuid_unique', XMLDB_KEY_UNIQUE, ['uuid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2025022000, 'local', 'stream');
    }

    // Force-add missing Zoom deletion fields (for environments where plugin version advanced but DB did not).
    if ($oldversion < 2026031800) {
        $table = new xmldb_table('local_stream_rec');
        $field1 = new xmldb_field('embedded_at', XMLDB_TYPE_INTEGER, '10', null, null, null, 0);
        $field2 = new xmldb_field('zoom_cloud_deleted', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, 0);
        if (!$dbman->field_exists($table, $field1)) {
            $dbman->add_field($table, $field1);
        }
        if (!$dbman->field_exists($table, $field2)) {
            $dbman->add_field($table, $field2);
        }
        upgrade_plugin_savepoint(true, 2026031800, 'local', 'stream');
    }

    if ($oldversion < 2026051700) {
        require_once($CFG->dirroot . '/local/stream/locallib.php');
        try {
            $help = new local_stream_help();
            $help->migrate_legacy_zoom_integration([
                    'migrateconfig' => true,
                    'migraterecords' => $help->legacy_zoom_rec_table_exists(),
            ]);
        } catch (\Throwable $e) {
            // A failed copy must not leave the plugin version behind, or the settings
            // page is missing and admin/settings.php throws sectionerror.
            mtrace('local_stream legacy migration failed: ' . $e->getMessage());
        }
        upgrade_plugin_savepoint(true, 2026051700, 'local', 'stream');
    }

    if ($oldversion < 2026051707) {
        $table = new xmldb_table('local_stream_qgen_log');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('videoid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('videotitle', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('qtype', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, null);
        $table->add_field('questioncount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('categoryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);

        $table->add_index('courseid', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
        $table->add_index('qtype', XMLDB_INDEX_NOTUNIQUE, ['qtype']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026051707, 'local', 'stream');
    }

    if ($oldversion < 2026112801) {
        $table = new xmldb_table('local_stream_action_log');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('recid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('action', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, null);
        $table->add_field('success', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('message', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('detail', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('recid', XMLDB_INDEX_NOTUNIQUE, ['recid']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026112801, 'local', 'stream');
    }

    if ($oldversion < 2026120201) {
        $table = new xmldb_table('local_stream_rec');
        $indexes = [
                new xmldb_index('course', XMLDB_INDEX_NOTUNIQUE, ['course']),
                new xmldb_index('moduleid', XMLDB_INDEX_NOTUNIQUE, ['moduleid']),
                new xmldb_index('email', XMLDB_INDEX_NOTUNIQUE, ['email']),
        ];
        foreach ($indexes as $index) {
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }

        upgrade_plugin_savepoint(true, 2026120201, 'local', 'stream');
    }

    return true;
}

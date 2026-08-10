<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_defaultqbank;

use backup;
use backup_controller;
use cm_info;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use restore_controller;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * Tests that backup, restore and duplication cannot leak a bank across courses.
 *
 * Covers tests 21 and 22 of the specification's test plan.
 *
 * The defect these guard against is not cosmetic. If a duplicated course's quiz kept pointing at the
 * source course's question bank, every question a teacher created from that quiz would be written
 * into a bank belonging to a different course, visible to whoever has access there.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_local_defaultqbank_plugin::class)]
#[CoversClass(\restore_local_defaultqbank_plugin::class)]
#[Group('local_defaultqbank')]
final class backup_restore_test extends \advanced_testcase {
    /** @var stdClass The source course. */
    private stdClass $source;

    /** @var cm_info The quiz in the source course. */
    private cm_info $quizcm;

    /** @var cm_info The shared bank in the source course. */
    private cm_info $bankcm;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $this->source = $generator->create_course();
        $this->quizcm = $this->get_cm($generator->create_module('quiz', ['course' => $this->source->id]));
        $this->bankcm = $this->get_cm(
            $generator->create_module('qbank', ['course' => $this->source->id, 'name' => 'Shared bank'])
        );
    }

    /**
     * Turn a module record returned by the data generator into a cm_info.
     *
     * @param stdClass $module a record with a cmid property, as create_module() returns
     * @return cm_info
     */
    private function get_cm(stdClass $module): cm_info {
        return get_fast_modinfo($module->course)->get_cm($module->cmid);
    }

    /**
     * Back up a whole course and restore it into a brand new one, which is what duplicating a
     * course does.
     *
     * @param stdClass $course the course to duplicate
     * @return stdClass the new course
     */
    private function duplicate_course(stdClass $course): stdClass {
        $backupid = $this->backup(
            $course->id,
            backup::TYPE_1COURSE,
            \core\context\course::instance($course->id)->id,
            'course'
        );
        $target = $this->getDataGenerator()->create_course();
        $this->restore($backupid, $target->id, backup::TARGET_NEW_COURSE);

        return $target;
    }

    /**
     * Back up a single activity, and extract the resulting archive.
     *
     * @param cm_info $cm the activity to back up
     * @return string the backup id
     */
    private function backup_activity(cm_info $cm): string {
        return $this->backup(
            $cm->id,
            backup::TYPE_1ACTIVITY,
            \core\context\module::instance($cm->id)->id,
            'activity'
        );
    }

    /**
     * Back up a course or a single activity, and extract the resulting archive.
     *
     * restore_controller reads the backup from an extracted directory under $CFG->tempdir, not from
     * the stored .mbz itself -- detect_backup_format() inspects moodle_backup.xml on disk. Skipping
     * the extraction leaves that directory empty, which detect_backup_format() reads as "not
     * moodle2 format" and drives the controller into STATUS_REQUIRE_CONV instead of
     * STATUS_NEED_PRECHECK, so execute_precheck() throws. This mirrors
     * core_backup_backup_restore_base_testcase::perform_backup().
     *
     * @param int $id course id, or course module id for an activity backup
     * @param string $type one of the backup::TYPE_* constants
     * @param int $contextid the context the backup file lives in
     * @param string $filearea the file area of the stored backup file, 'course' or 'activity'
     * @return string the backup id
     */
    private function backup(int $id, string $type, int $contextid, string $filearea): string {
        global $CFG, $USER;

        $bc = new backup_controller(
            $type,
            $id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            (int) $USER->id
        );
        $bc->execute_plan();
        $backupid = $bc->get_backupid();
        $bc->destroy();

        $fs = get_file_storage();
        $files = $fs->get_area_files($contextid, 'backup', $filearea, false, 'id ASC');
        $backupfile = reset($files);

        $path = $CFG->tempdir . DIRECTORY_SEPARATOR . 'backup' . DIRECTORY_SEPARATOR . $backupid;
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($backupfile, $path);

        return $backupid;
    }

    /**
     * Restore a backup into a course.
     *
     * @param string $backupid the backup to restore
     * @param int $courseid the target course
     * @param int $target one of the backup::TARGET_* constants
     * @return void
     */
    private function restore(string $backupid, int $courseid, int $target): void {
        global $USER;

        $rc = new restore_controller(
            $backupid,
            $courseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            (int) $USER->id,
            $target
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
    }

    /**
     * The single course module of a given type in a course.
     *
     * @param int $courseid the course
     * @param string $modname the module type
     * @return cm_info
     */
    private function only_cm(int $courseid, string $modname): cm_info {
        $instances = get_fast_modinfo($courseid)->get_instances_of($modname);
        $this->assertCount(1, $instances);

        return reset($instances);
    }

    /**
     * Test 21: after duplicating a course, the quiz override points at the duplicate's own bank and
     * never at the source course's bank.
     *
     * @return void
     */
    public function test_course_duplication_repoints_the_override_at_the_new_bank(): void {
        store::set_course_default((int) $this->bankcm->id, (int) $this->source->id);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);

        $copy = $this->duplicate_course($this->source);

        $newquiz = $this->only_cm((int) $copy->id, 'quiz');
        $newbank = $this->only_cm((int) $copy->id, 'qbank');

        $override = store::get_quiz_override((int) $newquiz->id);
        $this->assertNotNull($override, 'the override should survive a course duplication');
        $this->assertSame((int) $newbank->id, (int) $override->bankcmid);
        $this->assertNotSame(
            (int) $this->bankcm->id,
            (int) $override->bankcmid,
            'the duplicated quiz must not point at the source course\'s bank'
        );

        // And the resolver agrees, which is what actually decides where a question goes.
        $target = target_resolver::resolve_for_quiz($newquiz, policy::COURSE_DEFAULT);
        $this->assertNotNull($target);
        $this->assertSame((int) $newbank->id, $target->bankcmid);
    }

    /**
     * The course-default designation follows the duplicated bank, and the source course keeps its
     * own.
     *
     * @return void
     */
    public function test_course_duplication_carries_the_course_default(): void {
        store::set_course_default((int) $this->bankcm->id, (int) $this->source->id);

        $copy = $this->duplicate_course($this->source);

        $newbank = $this->only_cm((int) $copy->id, 'qbank');

        $newdefault = store::get_course_default((int) $copy->id);
        $this->assertNotNull($newdefault);
        $this->assertSame((int) $newbank->id, (int) $newdefault->bankcmid);

        $sourcedefault = store::get_course_default((int) $this->source->id);
        $this->assertNotNull($sourcedefault);
        $this->assertSame((int) $this->bankcm->id, (int) $sourcedefault->bankcmid);
    }

    /**
     * Test 22: a quiz restored on its own into another course loses its override and inherits, since
     * its target bank did not come with it.
     *
     * @return void
     */
    public function test_quiz_restored_alone_drops_the_override(): void {
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);

        $other = $this->getDataGenerator()->create_course();
        $backupid = $this->backup_activity($this->quizcm);
        $this->restore($backupid, (int) $other->id, backup::TARGET_EXISTING_ADDING);

        $newquiz = $this->only_cm((int) $other->id, 'quiz');

        $this->assertNull(
            store::get_quiz_override((int) $newquiz->id),
            'an override whose target bank was not restored must be dropped, not written through'
        );
        // Nothing points at the source bank, so nothing can write into another course's bank.
        $this->assertNull(target_resolver::resolve_for_quiz($newquiz, policy::COURSE_DEFAULT));
    }

    /**
     * A quiz pinned to its own private bank carries no pointer, so the pin survives any restore.
     *
     * @return void
     */
    public function test_useown_survives_a_restore_into_another_course(): void {
        store::set_quiz_override((int) $this->quizcm->id, null, useown: true);

        $other = $this->getDataGenerator()->create_course();
        $backupid = $this->backup_activity($this->quizcm);
        $this->restore($backupid, (int) $other->id, backup::TARGET_EXISTING_ADDING);

        $newquiz = $this->only_cm((int) $other->id, 'quiz');

        $override = store::get_quiz_override((int) $newquiz->id);
        $this->assertNotNull($override);
        $this->assertSame(1, (int) $override->useown);
        $this->assertNull($override->bankcmid);
    }

    /**
     * Restoring a bank into a course that already designates a default keeps the existing one.
     *
     * The unique key on courseid means something has to give. Keeping what the course already has is
     * the least surprising resolution: it does not silently demote a bank that nobody asked about.
     *
     * @return void
     */
    public function test_restoring_a_bank_does_not_displace_an_existing_default(): void {
        store::set_course_default((int) $this->bankcm->id, (int) $this->source->id);

        $other = $this->getDataGenerator()->create_course();
        $incumbent = $this->get_cm(
            $this->getDataGenerator()->create_module('qbank', ['course' => $other->id, 'name' => 'Incumbent'])
        );
        store::set_course_default((int) $incumbent->id, (int) $other->id);

        $backupid = $this->backup_activity($this->bankcm);
        $this->restore($backupid, (int) $other->id, backup::TARGET_EXISTING_ADDING);

        $default = store::get_course_default((int) $other->id);
        $this->assertNotNull($default);
        $this->assertSame((int) $incumbent->id, (int) $default->bankcmid);
    }

    /**
     * A quiz with no setting at all restores with no setting, rather than acquiring one.
     *
     * @return void
     */
    public function test_a_quiz_without_a_setting_stays_without_one(): void {
        $copy = $this->duplicate_course($this->source);

        $newquiz = $this->only_cm((int) $copy->id, 'quiz');

        $this->assertNull(store::get_quiz_override((int) $newquiz->id));
        $this->assertNull(store::get_course_default((int) $copy->id));
    }
}

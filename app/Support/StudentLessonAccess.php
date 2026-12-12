<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StudentLessonAccess
{
    /** @return list<int> */
    public static function allowedLessonIds(int $studentId, Collection $categories, bool $member = false): array
    {
        $categoryIds = $categories->pluck('id')->all();
        $lessonIds = $categories->flatMap(fn ($category) => $category->lessons->pluck('id'))->all();
        if ($lessonIds === []) return [];

        $progressTable = $member ? 'member_lesson_progress' : 'student_lesson_progress';
        $realizationTable = $member ? 'member_realizations' : 'student_realizations';
        $ownerColumn = $member ? 'member_id' : 'student_id';
        $completedCategories = $member ? [] : DB::table('student_category_progress')->where('student_id', $studentId)
            ->whereIn('category_id', $categoryIds)->whereNotNull('completed_at')->pluck('category_id')->map(fn ($id) => (int) $id)->all();
        $completedLessons = DB::table($progressTable)->where($ownerColumn, $studentId)
            ->whereIn('lesson_id', $lessonIds)->where('is_completed', true)->pluck('lesson_id')->map(fn ($id) => (int) $id)->all();
        $realizedLessons = DB::table($realizationTable)->where($ownerColumn, $studentId)
            ->whereIn('lesson_id', $lessonIds)->pluck('lesson_id')->map(fn ($id) => (int) $id)->all();
        $completed = array_fill_keys($completedLessons, true);
        $realized = array_fill_keys($realizedLessons, true);
        $completedCategory = array_fill_keys($completedCategories, true);
        if ($member) {
            foreach ($categories as $category) {
                $ids = $category->lessons->pluck('id')->map(fn ($id) => (int) $id)->all();
                if ($ids !== [] && count(array_intersect($ids, $completedLessons)) === count($ids) && count(array_intersect($ids, $realizedLessons)) === count($ids)) {
                    $completedCategory[(int) $category->id] = true;
                }
            }
        }
        $allowed = [];
        $previousCategoryId = null;

        foreach ($categories as $category) {
            $categoryAccessible = $previousCategoryId === null || (bool) $category->enable_first_lesson_access
                || isset($completedCategory[(int) $previousCategoryId]);
            $previousLessonId = null;
            foreach ($category->lessons as $lesson) {
                $lessonId = (int) $lesson->id;
                if ($categoryAccessible && ((bool) $category->unlock_all_lessons || $previousLessonId === null
                    || (isset($completed[$previousLessonId]) && isset($realized[$previousLessonId])))) {
                    $allowed[] = $lessonId;
                }
                $previousLessonId = $lessonId;
            }
            $previousCategoryId = (int) $category->id;
        }

        return $allowed;
    }

    public static function allows(int $studentId, int $lessonId, bool $member = false): bool
    {
        $target = DB::table('lessons as l')
            ->join('categories as c', 'c.id', '=', 'l.category_id')
            ->where('l.id', $lessonId)->where('l.is_published', true)
            ->where('c.is_active', true)->whereNull('c.deleted_at')->whereNull('l.deleted_at')
            ->first(['l.id', 'l.category_id', 'l.sort_order', 'c.sort_order as category_sort_order', 'c.enable_first_lesson_access', 'c.unlock_all_lessons']);

        if (!$target) return false;

        $previousCategory = DB::table('categories')
            ->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('sort_order', '<', $target->category_sort_order)
                ->orWhere(fn ($query) => $query->where('sort_order', $target->category_sort_order)->where('id', '<', $target->category_id)))
            ->orderByDesc('sort_order')->orderByDesc('id')->first(['id']);

        $categoryComplete = false;
        if ($previousCategory) {
            if ($member) {
                $previousIds = DB::table('lessons')->where('category_id', $previousCategory->id)->where('is_published', true)->whereNull('deleted_at')->pluck('id');
                $completedIds = DB::table('member_lesson_progress')->where('member_id', $studentId)->whereIn('lesson_id', $previousIds)->where('is_completed', true)->pluck('lesson_id');
                $realizedIds = DB::table('member_realizations')->where('member_id', $studentId)->whereIn('lesson_id', $previousIds)->pluck('lesson_id');
                $categoryComplete = $previousIds->isNotEmpty() && $previousIds->diff($completedIds)->isEmpty() && $previousIds->diff($realizedIds)->isEmpty();
            } else {
                $categoryComplete = DB::table('student_category_progress')->where('student_id', $studentId)->where('category_id', $previousCategory->id)->whereNotNull('completed_at')->exists();
            }
        }
        $categoryAccessible = !$previousCategory || (bool) $target->enable_first_lesson_access || $categoryComplete;
        if (!$categoryAccessible) return false;
        if ((bool) $target->unlock_all_lessons) return true;

        $previousLesson = DB::table('lessons')
            ->where('category_id', $target->category_id)->where('is_published', true)->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('sort_order', '<', $target->sort_order)
                ->orWhere(fn ($query) => $query->where('sort_order', $target->sort_order)->where('id', '<', $target->id)))
            ->orderByDesc('sort_order')->orderByDesc('id')->first(['id']);

        if (!$previousLesson) return true;

        $progressTable = $member ? 'member_lesson_progress' : 'student_lesson_progress';
        $realizationTable = $member ? 'member_realizations' : 'student_realizations';
        $ownerColumn = $member ? 'member_id' : 'student_id';
        return DB::table($progressTable.' as p')
            ->where('p.'.$ownerColumn, $studentId)->where('p.lesson_id', $previousLesson->id)->where('p.is_completed', true)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from($realizationTable.' as r')->whereColumn('r.lesson_id', 'p.lesson_id')->where('r.'.$ownerColumn, $studentId))
            ->exists();
    }
}

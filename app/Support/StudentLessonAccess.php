<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StudentLessonAccess
{
    /** @return list<int> */
    public static function allowedLessonIds(int $studentId, Collection $categories): array
    {
        $categoryIds = $categories->pluck('id')->all();
        $lessonIds = $categories->flatMap(fn ($category) => $category->lessons->pluck('id'))->all();
        if ($lessonIds === []) return [];

        $completedCategories = DB::table('student_category_progress')->where('student_id', $studentId)
            ->whereIn('category_id', $categoryIds)->whereNotNull('completed_at')->pluck('category_id')->map(fn ($id) => (int) $id)->all();
        $completedLessons = DB::table('student_lesson_progress')->where('student_id', $studentId)
            ->whereIn('lesson_id', $lessonIds)->where('is_completed', true)->pluck('lesson_id')->map(fn ($id) => (int) $id)->all();
        $realizedLessons = DB::table('student_realizations')->where('student_id', $studentId)
            ->whereIn('lesson_id', $lessonIds)->pluck('lesson_id')->map(fn ($id) => (int) $id)->all();
        $completed = array_fill_keys($completedLessons, true);
        $realized = array_fill_keys($realizedLessons, true);
        $completedCategory = array_fill_keys($completedCategories, true);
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

    public static function allows(int $studentId, int $lessonId): bool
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

        $categoryAccessible = !$previousCategory || (bool) $target->enable_first_lesson_access || DB::table('student_category_progress')
            ->where('student_id', $studentId)->where('category_id', $previousCategory->id)->whereNotNull('completed_at')->exists();
        if (!$categoryAccessible) return false;
        if ((bool) $target->unlock_all_lessons) return true;

        $previousLesson = DB::table('lessons')
            ->where('category_id', $target->category_id)->where('is_published', true)->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('sort_order', '<', $target->sort_order)
                ->orWhere(fn ($query) => $query->where('sort_order', $target->sort_order)->where('id', '<', $target->id)))
            ->orderByDesc('sort_order')->orderByDesc('id')->first(['id']);

        if (!$previousLesson) return true;

        return DB::table('student_lesson_progress as p')
            ->where('p.student_id', $studentId)->where('p.lesson_id', $previousLesson->id)->where('p.is_completed', true)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('student_realizations as r')->whereColumn('r.lesson_id', 'p.lesson_id')->where('r.student_id', $studentId))
            ->exists();
    }
}

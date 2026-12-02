<?php

namespace App\Http\Controllers\Api;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonCompletion;
use App\Models\ProgressRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CourseController extends Controller
{
    public function show(Request $request, $id)
    {
        $user = Auth::user();

        $studentId = null;
        if ($user->role === 'parent' && $request->filled('student_id')) {
            $studentId = (int) $request->student_id;
        } else {
            $studentId = $user->id;
        }

        $course = Course::with(['lessons' => function ($q) {
            $q->orderBy('week_number');
        }])->findOrFail($id);

        // ── Completed lesson IDs (not week numbers) ──────────────────────────
        $completedLessonIds = LessonCompletion::where('user_id', $studentId)
            ->where('course_id', $id)
            ->pluck('lesson_id')
            ->map(fn($v) => (int) $v)
            ->toArray();

        // ── Last completion timestamp for 7-day rule ─────────────────────────
        $lastCompletion = LessonCompletion::where('user_id', $studentId)
            ->where('course_id', $id)
            ->latest('completed_at')
            ->first();

        // ── Build a map of week_number → lesson_id so we can look up the
        //    previous week's lesson ID correctly.
        //
        //    FIX (Year 4 "cannot move to next topic"):
        //    The original code used:
        //        $previousWeekId = $lesson->week_number - 1;
        //        $wasPreviousWeekDone = in_array($previousWeekId, $completedLessonIds);
        //    This compares a WEEK NUMBER (e.g. 2) against an array of LESSON IDs
        //    (e.g. [45, 46, 47]). They never match, so every lesson beyond
        //    week 1 stays permanently locked.
        //
        //    The fix builds a week_number → lesson_id lookup from the same
        //    lesson list and checks the actual lesson_id of the previous week.
        // ────────────────────────────────────────────────────────────────────
        $weekToLessonId = [];
        foreach ($course->lessons as $lesson) {
            $weekToLessonId[(int) $lesson->week_number] = (int) $lesson->id;
        }

        foreach ($course->lessons as $lesson) {
            $weekNumber = (int) $lesson->week_number;

            if ($weekNumber === 1) {
                $lesson->is_locked = false;
                continue;
            }

            // Look up the lesson ID for the previous week
            $prevWeekNumber   = $weekNumber - 1;
            $prevLessonId     = $weekToLessonId[$prevWeekNumber] ?? null;

            $wasPreviousWeekDone = $prevLessonId !== null
                && in_array($prevLessonId, $completedLessonIds, true);

            // 7-day cooldown between weeks (keeps weekly pace)
            $canUnlock = $lastCompletion
                && now()->diffInDays($lastCompletion->completed_at) >= 7;

            // Week 2 onwards: previous week must be done AND 7 days elapsed
            $lesson->is_locked = !$wasPreviousWeekDone || !$canUnlock;
        }

        return response()->json(['course' => $course]);
    }

    // ── Other methods (complete, start, etc.) remain unchanged ───────────────
    // Only the show() locking logic needed fixing.
}

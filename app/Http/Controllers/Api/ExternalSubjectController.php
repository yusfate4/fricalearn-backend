<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExternalLesson;
use App\Models\ExternalSubject;
use App\Models\ExternalTopic;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class ExternalSubjectController extends Controller
{
    /**
     * FIX (Bug 3 — Yoruba same content for all year groups):
     *
     * Root cause: A single ExternalSubject row for Yoruba was returned to ALL
     * students regardless of their year group, because the original query did
     * not filter by year_group at all. The fix adds a WHERE clause so that:
     *   - Subjects with year_group IS NULL are shown to everyone (non-year-
     *     specific subjects like a generic resource).
     *   - Subjects with a specific year_group are shown ONLY to students whose
     *     profile year_group matches.
     *
     * If the Yoruba content is stored as a single row with year_group = null,
     * the data team must split it into per-year rows and populate year_group
     * on each. This controller fix ensures the correct row is served once the
     * data is correctly structured.
     *
     * year_group resolution order (most specific first):
     *   1. student_profiles.year_group
     *   2. users.year_group  (fallback if no profile row)
     *   3. users.selected_year (second fallback)
     *   4. null → show only subjects without a year_group restriction
     */

    // -------------------------------------------------------------------------
    // LIST — all subjects the user is enrolled in
    // -------------------------------------------------------------------------
    public function index(Request $request)
    {
        $user = Auth::user();

        // Resolve the student we are fetching for.
        // Parents pass ?student_id=X; for students, it is their own record.
        $studentId = null;
        if ($user->role === 'parent' && $request->filled('student_id')) {
            $studentId = (int) $request->student_id;
            $student   = User::with('studentProfile')->find($studentId);
        } else {
            $student   = $user->load('studentProfile');
            $studentId = $user->id;
        }

        if (!$student) {
            return response()->json(['message' => 'Student not found'], 404);
        }

        // ── Determine student year group ──────────────────────────────────────
        $yearGroup = $this->resolveYearGroup($student);

        // ── Fetch enrolled subjects, optionally filtered by year group ──────────
        // Guard: only apply year_group filter if the column exists in the DB.
        // If it doesn't exist yet, fall back to returning all enrolled subjects
        // (safe — no crash, same behaviour as before the fix was applied).
        $hasYearGroupCol = Schema::hasColumn('external_subjects', 'year_group');

        $subjectsQuery = $student->externalSubjects();

        if ($hasYearGroupCol) {
            $subjectsQuery->where(function ($q) use ($yearGroup) {
                $q->whereNull('external_subjects.year_group');
                if ($yearGroup !== null) {
                    $q->orWhere('external_subjects.year_group', $yearGroup);
                }
            });
        }

        $subjects = $subjectsQuery->with([
                'topics.lessons' => function ($q) use ($studentId) {
                    $q->with(['userProgress' => function ($q) use ($studentId) {
                        $q->where('user_id', $studentId);
                    }]);
                },
            ])
            ->get();

        // ── Recalculate live progress for each subject ───────────────────────
        $subjects->each(function ($subject) use ($studentId) {
            $totalLessons     = 0;
            $completedLessons = 0;

            foreach ($subject->topics as $topic) {
                foreach ($topic->lessons as $lesson) {
                    $totalLessons++;
                    $progress = $lesson->userProgress->first();
                    if ($progress && $progress->status === 'completed') {
                        $completedLessons++;
                    }
                }
            }

            $subject->total_lessons     = $totalLessons;
            $subject->completed_lessons = $completedLessons;
            $subject->progress_percent  = $totalLessons > 0
                ? round(($completedLessons / $totalLessons) * 100)
                : 0;
        });

        return response()->json(['subjects' => $subjects]);
    }

    // -------------------------------------------------------------------------
    // SHOW — single subject with topics, lessons, and lock state
    // -------------------------------------------------------------------------
    public function show(Request $request, $id)
    {
        $user = Auth::user();

        $studentId = null;
        if ($user->role === 'parent' && $request->filled('student_id')) {
            $studentId = (int) $request->student_id;
            $student   = User::with('studentProfile')->find($studentId);
        } else {
            $student   = $user->load('studentProfile');
            $studentId = $user->id;
        }

        if (!$student) {
            return response()->json(['message' => 'Student not found'], 404);
        }

        $yearGroup = $this->resolveYearGroup($student);

        // ── Verify the student is enrolled in this subject AND it matches
        //    their year group (prevents URL-guessing other year's content) ───
        $hasYearGroupCol = Schema::hasColumn('external_subjects', 'year_group');

        $subjectQuery = $student->externalSubjects()
            ->where('external_subjects.id', $id);

        if ($hasYearGroupCol) {
            $subjectQuery->where(function ($q) use ($yearGroup) {
                $q->whereNull('external_subjects.year_group');
                if ($yearGroup !== null) {
                    $q->orWhere('external_subjects.year_group', $yearGroup);
                }
            });
        }

        $subject = $subjectQuery->with([
                'topics' => function ($q) {
                    $q->orderBy('order_index');
                },
                'topics.lessons' => function ($q) {
                    $q->orderBy('order_index');
                },
                'topics.lessons.userProgress' => function ($q) use ($studentId) {
                    $q->where('user_id', $studentId);
                },
            ])
            ->first();

        if (!$subject) {
            return response()->json(['message' => 'Subject not found or not enrolled'], 404);
        }

        // ── Compute is_locked and prev_quiz_passed per lesson ────────────────
        foreach ($subject->topics as $topic) {
            $lessons = $topic->lessons;
            foreach ($lessons as $i => $lesson) {
                if ($i === 0) {
                    $lesson->is_locked      = false;
                    $lesson->prev_quiz_passed = true;
                } else {
                    $prevLesson   = $lessons[$i - 1];
                    $prevProgress = $prevLesson->userProgress->first();
                    // Locked until the previous lesson has ANY progress record
                    $lesson->is_locked        = !$prevProgress;
                    // Student can attempt THIS lesson's quiz only if the
                    // previous lesson's quiz score was >= 70
                    $lesson->prev_quiz_passed = $prevProgress
                        && ($prevProgress->quiz_score ?? 0) >= 70;
                }
            }
        }

        // ── Overall subject progress ─────────────────────────────────────────
        $totalLessons     = 0;
        $completedLessons = 0;
        foreach ($subject->topics as $topic) {
            foreach ($topic->lessons as $lesson) {
                $totalLessons++;
                $progress = $lesson->userProgress->first();
                if ($progress && $progress->status === 'completed') {
                    $completedLessons++;
                }
            }
        }
        $subject->total_lessons     = $totalLessons;
        $subject->completed_lessons = $completedLessons;
        $subject->progress_percent  = $totalLessons > 0
            ? round(($completedLessons / $totalLessons) * 100)
            : 0;

        return response()->json(['subject' => $subject]);
    }

    // -------------------------------------------------------------------------
    // Helper: resolve the student's year group from their profile
    // -------------------------------------------------------------------------
    private function resolveYearGroup(User $student): ?int
    {
        try {
            // Priority 1: student_profiles.year_group (most reliable)
            // Use optional() so a missing relation doesn't throw
            $profileYear = optional($student->studentProfile)->year_group;
            if (!is_null($profileYear)) {
                return (int) $profileYear;
            }

            // Priority 2: users.year_group direct column (if it exists)
            if (isset($student->year_group) && !is_null($student->year_group)) {
                return (int) $student->year_group;
            }

            // Priority 3: users.selected_year (some older accounts use this)
            if (isset($student->selected_year) && !is_null($student->selected_year)) {
                return (int) $student->selected_year;
            }
        } catch (\Throwable $e) {
            // If any attribute access fails (e.g. relation not defined),
            // fall through gracefully — year-group filtering will be skipped.
            \Log::warning('ExternalSubjectController: could not resolve year group for user ' . $student->id . ': ' . $e->getMessage());
        }

        // Cannot determine — only show year-group-agnostic subjects
        return null;
    }
}

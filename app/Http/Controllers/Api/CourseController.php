<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseEnrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Cloudinary\Cloudinary;

class CourseController extends Controller
{
    /**
     * 🚀 Helper to get a configured Cloudinary instance
     */
    private function getCloudinary()
    {
        return new Cloudinary([
            'cloud' => [
                'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
                'api_key'    => env('CLOUDINARY_API_KEY'),
                'api_secret' => env('CLOUDINARY_API_SECRET'),
            ],
        ]);
    }

    public function index(Request $request)
    {
        try {
            $user = $request->user();

            // 🕵️ Get ID from Header or Query Param
            $activeStudentId = $request->header('X-Active-Student-Id') ?: $request->query('student_id');

            \Log::info('CourseController index called', [
                'user_id' => $user ? $user->id : null,
                'user_role' => $user ? $user->role : null,
                'active_student_id' => $activeStudentId
            ]);

            // 👑 1. ADMIN: See everything
            if ($user && ($user->role === 'admin' || $user->is_admin == 1)) {
                return response()->json(Course::withCount(['modules'])->latest()->get());
            }

            /**
             * 🛒 2. PARENT SHOPPING / GENERAL VIEW
             */
            if (!$activeStudentId || ($user && $user->role === 'parent' && empty($activeStudentId))) {
                $catalog = Course::where('is_published', true)
                    ->withCount(['modules'])
                    ->latest()
                    ->get();

                return response()->json($catalog);
            }

            // 🛡️ 3. STUDENT / CLASSROOM VIEW: Only show PAID/ACTIVE courses
            $enrolledCourseIds = CourseEnrollment::where('student_id', $activeStudentId)
                ->where('status', 'active')
                ->pluck('course_id')
                ->toArray();

            \Log::info('Enrolled course IDs', ['course_ids' => $enrolledCourseIds]);

            $courses = Course::whereIn('id', $enrolledCourseIds)
                ->where('is_published', true)
                ->withCount(['modules'])
                ->latest()
                ->get();

            return response()->json($courses);

        } catch (\Exception $e) {
            \Log::error('CourseController index error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * 👨‍👩‍👧‍👦 Parent: Fetch courses for browsing or impersonation
     */
    public function getParentCourses(Request $request)
    {
        try {
            $activeStudentId = $request->header('X-Active-Student-Id') ?: $request->query('student_id');

            if ($activeStudentId) {
                $enrolledCourseIds = CourseEnrollment::where('student_id', $activeStudentId)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->pluck('course_id');

                return response()->json(
                    Course::whereIn('id', $enrolledCourseIds)
                        ->where('is_published', true)
                        ->withCount('modules')
                        ->get()
                );
            }

            return response()->json(Course::where('is_published', true)->withCount('modules')->get());
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * 🎓 Get enrolled courses for the authenticated student
     * Used by: Student Dashboard → "My Courses" page
     */
    public function getEnrolledCourses(Request $request)
    {
        try {
            $user = $request->user();

            // Check for parent impersonation
            $activeStudentId = $request->header('X-Active-Student-Id');

            // Use impersonated student ID if parent is viewing, otherwise use own ID
            $studentId = $activeStudentId ?: $user->id;

            // Get enrolled course IDs for this student
            $enrolledCourseIds = CourseEnrollment::where('student_id', $studentId)
                ->where('status', 'active')
                ->pluck('course_id')
                ->toArray();

            // Fetch the actual course details with module counts
            $courses = Course::whereIn('id', $enrolledCourseIds)
                ->where('is_published', true)
                ->withCount('modules')
                ->get()
                ->map(function($course) {
                    $course->modules_count = $course->modules_count ?? 0;
                    return $course;
                });

            return response()->json([
                'courses' => $courses
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * 📖 Show a specific course
     *
     * FIX (Year 4 "cannot move to next topic"): the original compared the
     * previous WEEK NUMBER against an array of completed LESSON IDs, so any
     * lesson past week 1 never unlocked. We now look up the lesson that sits
     * in the previous week and check ITS id against the completed ids.
     * Everything else in this method is unchanged.
     */
  public function show(Request $request, $id)
{
    try {
        // 1. Fetch the course with its nested modules and lessons
        $course = Course::with([
            'modules' => function($query) { $query->orderBy('order_index', 'asc'); },
            'modules.lessons' => function($query) { $query->orderBy('week_number', 'asc'); }
        ])->find($id);

        if (!$course) return response()->json(['message' => 'Course not found'], 404);

        $activeStudentId = $request->header('X-Active-Student-Id') ?: $request->query('student_id');

        if ($activeStudentId) {
            // 2. Fetch all completed lessons for this student
            $completions = DB::table('lesson_completions')
                ->where('student_id', $activeStudentId)
                ->orderBy('completed_at', 'desc')
                ->get();

            $completedLessonIds = $completions->pluck('lesson_id')->map(fn($v) => (int) $v)->toArray();
            $lastCompletion = $completions->first();

            // Course-wide week_number => lesson_id map (fallback when the
            // previous week lives in a different module)
            $courseWeekMap = [];
            foreach ($course->modules as $m) {
                foreach ($m->lessons as $l) {
                    $courseWeekMap[(int) $l->week_number][] = (int) $l->id;
                }
            }

            // 3. Map through lessons to apply locking rules
            $course->modules->each(function ($module) use ($completedLessonIds, $lastCompletion, $courseWeekMap) {
                // week_number => lesson_id within this module
                $moduleWeekMap = [];
                foreach ($module->lessons as $l) {
                    $moduleWeekMap[(int) $l->week_number] = (int) $l->id;
                }

                $module->lessons->each(function ($lesson) use ($completedLessonIds, $lastCompletion, $moduleWeekMap, $courseWeekMap) {
                    $lesson->is_completed = in_array((int) $lesson->id, $completedLessonIds, true);

                    // Logic: Week 1 is always open
                    if ((int) $lesson->week_number <= 1) {
                        $lesson->is_locked = false;
                    } else {
                        // Check if the previous week was completed (by LESSON ID)
                        $prevWeek = (int) $lesson->week_number - 1;

                        if (isset($moduleWeekMap[$prevWeek])) {
                            $prevIds = [$moduleWeekMap[$prevWeek]];
                        } else {
                            $prevIds = $courseWeekMap[$prevWeek] ?? [];
                        }

                        $wasPreviousWeekDone = !empty($prevIds)
                            && count(array_intersect($prevIds, $completedLessonIds)) > 0;

                        // Enforce 7-day rule from the last completion
                        $canUnlock = $lastCompletion && now()->diffInDays($lastCompletion->completed_at) >= 7;

                        $lesson->is_locked = !$wasPreviousWeekDone || !$canUnlock;

                        if ($lesson->is_locked && $lastCompletion) {
                            $lesson->unlocks_at = \Carbon\Carbon::parse($lastCompletion->completed_at)->addDays(7);
                        }
                    }
                });
            });
        }

        return response()->json($course);
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
}

    /**
     * 🔐 Admin: Store (Cloudinary Integrated)
     */
 public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255|unique:courses',
            'category' => 'required|string',
            'subject' => 'required|string',
            'level' => 'required|string',
            'description' => 'required|string',
            'price_ngn' => 'required|numeric',
            'price_gbp' => 'required|numeric',
            'image' => 'required|image|max:5120',
        ]);

        try {
            $cloudinary = $this->getCloudinary();

            $upload = $cloudinary->uploadApi()->upload(
                $request->file('image')->getRealPath(),
                ['folder' => 'fricalearn/courses']
            );

            $uploadedFileUrl = $upload['secure_url'];

            // 🛡️ Remove 'image' from array before creating, add 'thumbnail_url'
            $courseData = $validated;
            unset($courseData['image']);

            $course = Course::create(array_merge($courseData, [
                'thumbnail_url' => $uploadedFileUrl,
                'created_by' => auth()->id(),
                'is_published' => true,
            ]));

            return response()->json($course, 201);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Cloudinary Upload Failed: ' . $e->getMessage()], 500);
        }
    }

    /**
     * 📝 Admin: Update (Cloudinary Integrated)
     */
    public function update(Request $request, $id)
    {
        $course = Course::findOrFail($id);

        // Don't validate 'title' as unique if it's the same course
        $validated = $request->validate([
            'title' => 'string|max:255|unique:courses,title,' . $id,
            'category' => 'string',
            'subject' => 'string',
            'level' => 'string',
            'description' => 'string',
            'price_ngn' => 'numeric',
            'price_gbp' => 'numeric',
            'image' => 'nullable|image|max:5120',
        ]);

        try {
            $data = $request->except('image');

            if ($request->hasFile('image')) {
                $cloudinary = $this->getCloudinary();

                $upload = $cloudinary->uploadApi()->upload(
                    $request->file('image')->getRealPath(),
                    ['folder' => 'fricalearn/courses']
                );

                $data['thumbnail_url'] = $upload['secure_url'];
            }

            $course->update($data);
            return response()->json(['message' => 'Course updated successfully', 'course' => $course]);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Update Failed: ' . $e->getMessage()], 500);
        }
    }

    /**
     * 🗑️ Admin: Delete
     */
    public function destroy($id)
    {
        $course = Course::findOrFail($id);
        $course->delete();
        return response()->json(['message' => 'Course deleted successfully']);
    }
}

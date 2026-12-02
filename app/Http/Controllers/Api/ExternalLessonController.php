<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExternalLesson;
use App\Models\ExternalTopic;
use App\Models\UserExternalLessonProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\StudentProfile;

class ExternalLessonController extends Controller
{
    private function oakApiUrl(): string { return rtrim(config('services.oak.api_url'), '/'); }
    private function oakApiKey(): string { return config('services.oak.api_key'); }

    /**
     * Helper to securely resolve and unlock Oak Academy signed/redirect URLs on the fly
     */
    private function resolveOakUrl(?string $url, string $apiKey): ?string
    {
        if (empty($url) || !str_contains($url, 'thenational.academy')) return $url;
        try {
            $res = Http::withoutRedirecting()->withToken($apiKey)->get($url);
            $status = $res->status();

            if ($status >= 300 && $status < 400) {
                return $res->header('Location');
            } elseif ($status === 200) {
                $data = $res->json();
                return $data['url'] ?? $data['fileUrl'] ?? $data['presentationUrl'] ?? $data['videoUrl'] ?? $data['signedUrl'] ?? null;
            }
        } catch (\Exception $e) {
            Log::error("Oak URL resolution failed: " . $e->getMessage());
        }
        return null;
    }

    // =========================================================
    // GET ALL LESSONS FOR A TOPIC
    // =========================================================

    public function indexByTopic($topicId)
    {
        $topic = ExternalTopic::with(['lessons' => function ($q) {
            $q->orderBy('order_index');
        }])->findOrFail($topicId);
        return response()->json(['success' => true, 'topic' => $topic]);
    }

    // =========================================================
    // GET SINGLE LESSON — lazy fetch & security check
    // =========================================================

    public function show(Request $request, $id)
    {
        $lesson = ExternalLesson::with('topic.subject')->findOrFail($id);
        $studentId = $request->query('student_id') ?: auth()->id();

        // Auto-create progress record on lesson open so the student's journey is tracked
        UserExternalLessonProgress::firstOrCreate(
            ['user_id' => $studentId, 'lesson_id' => $id],
            ['status' => 'in_progress', 'started_at' => now(), 'video_watched' => false]
        );
        // -----------------------------------------------------------------
        
        if ($this->needsOakContent($lesson)) {
            $lesson = $this->fetchAndStoreOakContent($lesson);
        }

        $apiKey = $this->oakApiKey();

        // 1. Resolve Media URLs on the fly
        $lesson->video_url = $this->resolveOakUrl($lesson->video_url, $apiKey);
        $lesson->slide_url = $this->resolveOakUrl($lesson->slide_url, $apiKey);

        // 2. Resolve Worksheet PDFs hidden inside the metadata JSON
        $metadata = json_decode($lesson->worksheet_url, true);
        if (is_array($metadata)) {
            if (!empty($metadata['worksheet_pdf'])) {
                $metadata['worksheet_pdf'] = $this->resolveOakUrl($metadata['worksheet_pdf'], $apiKey);
            }
            if (!empty($metadata['worksheet_answers_pdf'])) {
                $metadata['worksheet_answers_pdf'] = $this->resolveOakUrl($metadata['worksheet_answers_pdf'], $apiKey);
            }
            $lesson->worksheet_url = json_encode($metadata);
        }

        $progress = UserExternalLessonProgress::where('user_id', $studentId)
            ->where('lesson_id', $id)
            ->first();

        return response()->json([
            'success'  => true,
            'lesson'   => $lesson,
            'progress' => $progress,
            'next_lesson_id' => $this->nextLessonId((int) $id),
        ]);
    }

    /**
     * Next lesson in the subject's global order (topic order, then lesson order).
     * Returns null when this is the last lesson.
     */
    private function nextLessonId(int $lessonId): ?int
    {
        $subjectId = DB::table('external_lessons as l')
            ->join('external_topics as t', 't.id', '=', 'l.topic_id')
            ->where('l.id', $lessonId)
            ->value('t.subject_id');
        if (!$subjectId) return null;

        $ids = ExternalLesson::join('external_topics', 'external_lessons.topic_id', '=', 'external_topics.id')
            ->where('external_topics.subject_id', $subjectId)
            ->orderBy('external_topics.order_index', 'asc')
            ->orderBy('external_lessons.order_index', 'asc')
            ->pluck('external_lessons.id')
            ->map(fn($v) => (int) $v)
            ->toArray();

        $idx = array_search($lessonId, $ids, true);
        return ($idx !== false && isset($ids[$idx + 1])) ? $ids[$idx + 1] : null;
    }

    private function needsOakContent(ExternalLesson $lesson): bool
    {
        if (empty($lesson->external_id) || !empty($lesson->description)) return false;
        $subject = optional(optional($lesson->topic)->subject);
        return $subject->source === 'Oak National Academy';
    }

    private function fetchAndStoreOakContent(ExternalLesson $lesson): ExternalLesson
    {
        $slug    = $lesson->external_id;
        $apiUrl  = $this->oakApiUrl();
        $apiKey  = $this->oakApiKey();
        $updates = [];

        Log::info("Oak lazy fetch: {$slug}");

        try {
            // ── Summary ───────────────────────────────────────
            $summaryRes = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}", 'Accept' => 'application/json',
            ])->timeout(20)->get("{$apiUrl}/lessons/{$slug}/summary");

            $metadata = ['outcome' => null, 'key_points' => [], 'keywords' => [], 'misconceptions' => []];

            if ($summaryRes->successful()) {
                $s = $summaryRes->json();
                $metadata['outcome']        = $s['pupilLessonOutcome'] ?? null;
                $metadata['key_points']     = array_values(array_filter(array_map(function($p) { return $p['keyLearningPoint'] ?? null; }, $s['keyLearningPoints'] ?? [])));
                $metadata['keywords']       = array_map(function($kw) { return ['keyword' => $kw['keyword'] ?? '', 'description' => $kw['description'] ?? '']; }, $s['lessonKeywords'] ?? []);
                $metadata['misconceptions'] = array_map(function($m) { return ['misconception' => $m['misconception'] ?? '', 'response' => $m['response'] ?? '']; }, $s['misconceptionsAndCommonMistakes'] ?? []);
            }

            // ── Transcript ────────────────────────────────────
            $transcriptRes = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}", 'Accept' => 'application/json',
            ])->timeout(20)->get("{$apiUrl}/lessons/{$slug}/transcript");

            if ($transcriptRes->successful()) {
                $t = ($transcriptRes->json())['transcript'] ?? null;
                $updates['description'] = ($t && strlen(trim($t)) > 30)
                    ? substr(trim($t), 0, 10000)
                    : ($metadata['outcome'] ?? 'fetched');
            } else {
                $updates['description'] = $metadata['outcome'] ?? 'fetched';
            }

            // ── Quiz (Starter & Exit) ─────────────────────────
            $quizRes = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}", 'Accept' => 'application/json',
            ])->timeout(20)->get("{$apiUrl}/lessons/{$slug}/quiz");

            if ($quizRes->successful()) {
                $rawQuiz = $quizRes->json();
                $updates['quiz_data'] = json_encode([
                    'starter' => $this->normaliseOakQuizData($rawQuiz['starterQuiz'] ?? []),
                    'exit'    => $this->normaliseOakQuizData($rawQuiz['exitQuiz'] ?? []),
                ]);
            }

            // ── Assets (Video, Slides, Worksheets) ────────────
            $assetsRes = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}", 'Accept' => 'application/json',
            ])->timeout(20)->get("{$apiUrl}/lessons/{$slug}/assets");

            $videoUrlToSave      = null;
            $slideUrlToSave      = null;
            $worksheetUrl        = null;
            $worksheetAnswersUrl = null;

            if ($assetsRes->successful()) {
                $assetsData = $assetsRes->json();
                if (isset($assetsData['assets']) && is_array($assetsData['assets'])) {
                    foreach ($assetsData['assets'] as $asset) {
                        $type = $asset['type'] ?? '';
                        $url  = $asset['url'] ?? null;
                        
                        if ($type === 'video') $videoUrlToSave = $url;
                        if ($type === 'slideDeck') $slideUrlToSave = $url;
                        if ($type === 'worksheet') $worksheetUrl = $url;
                        if ($type === 'worksheetAnswers') $worksheetAnswersUrl = $url;
                    }
                }
            }
            
            $updates['video_url'] = $videoUrlToSave ? substr($videoUrlToSave, 0, 255) : null;
            $updates['slide_url'] = $slideUrlToSave ? substr($slideUrlToSave, 0, 255) : null;
            
            $metadata['worksheet_pdf'] = $worksheetUrl;
            $metadata['worksheet_answers_pdf'] = $worksheetAnswersUrl;
            $updates['worksheet_url'] = json_encode($metadata);

        } catch (\Exception $e) {
            Log::error("Oak fetch error for {$slug}: " . $e->getMessage());
            $updates['description'] = 'fetched';
        }

        DB::table('external_lessons')->where('id', $lesson->id)->update(array_merge($updates, ['updated_at' => now()]));
        return ExternalLesson::with('topic.subject')->find($lesson->id);
    }

    private function normaliseOakQuizData(array $source): array
    {
        $questions = [];

        foreach ($source as $q) {
            $questionText = $q['question'] ?? null;
            if (!$questionText || !empty($q['questionImage'])) continue;

            $options = []; $correctAnswer = null;

            foreach ($q['answers'] ?? [] as $answer) {
                $content = $answer['content'] ?? null;
                if (empty($content) || !is_string($content)) continue;
                if (strlen(trim($content)) === 1 && ctype_alpha($content)) continue;
                $options[] = $content;
                if (($answer['distractor'] ?? true) === false) $correctAnswer = $content;
            }

            if (count($options) < 2 || !$correctAnswer || !in_array($correctAnswer, $options)) continue;

            $questions[] = [
                'question'       => $questionText,
                'options'        => $options,
                'correct_answer' => $correctAnswer,
                'correct_index'  => array_search($correctAnswer, $options),
                'explanation'    => null,
            ];
        }

        return $questions;
    }

    // =========================================================
    // UPDATE PROGRESS
    // =========================================================

    public function updateProgress(Request $request, $id)
    {
        $user      = auth()->user();
        // Support parent impersonation via query string
        $studentId = $request->query('student_id') ?: $user->id;

        $updateData = [
            'status'        => $request->status ?? 'in_progress',
            'video_watched' => $request->video_watched ?? false,
        ];

        // Only set started_at on first start
        if (($request->status ?? 'in_progress') === 'in_progress') {
            $existing = UserExternalLessonProgress::where('user_id', $studentId)
                ->where('lesson_id', $id)->first();
            if (!$existing) {
                $updateData['started_at'] = now();
            }
        }

        if ($request->status === 'completed') {
            $updateData['completed_at'] = now();
        }

        $progress = UserExternalLessonProgress::updateOrCreate(
            ['user_id' => $studentId, 'lesson_id' => $id],
            $updateData
        );
        return response()->json([
            'success'        => true,
            'progress'       => $progress,
            'next_lesson_id' => $this->nextLessonId((int) $id),
        ]);
    }

    // =========================================================
    // SUBMIT QUIZ
    // =========================================================

   public function submitQuiz(Request $request, $lessonId)
    {
        $user = auth()->user();
        
        // Handle parent impersonation or direct student
        $studentId = $request->query('student_id') ?: ($user->role === 'parent' ? $request->input('student_id') : $user->id);
        $studentUser = \App\Models\User::findOrFail($studentId);

        $lesson   = DB::table('external_lessons')->find($lessonId);
        $quizData = json_decode($lesson->quiz_data, true);

        if (!$quizData) {
            return response()->json(['success' => false, 'message' => 'No quiz available.'], 422);
        }

        $questions = $quizData['exit'] ?? ($quizData[0]['question'] ? $quizData : ($quizData['questions'] ?? []));

        if (empty($questions)) {
            return response()->json(['success' => false, 'message' => 'No exit quiz questions available.'], 422);
        }

        $answers   = $request->answers ?? [];

        $correct  = 0; $wrongIds = [];
        foreach ($questions as $i => $q) {
            $userAns   = trim($answers['q' . ($i + 1)] ?? '');
            
            // Collect all possible correct key variations
            $rightAns1 = trim($q['correct_answer'] ?? '');
            $rightAns2 = trim($q['correct'] ?? '');
            $correctIdx = $q['correct_index'] ?? null;
            $rightAns3 = ($correctIdx !== null && isset($q['options'][$correctIdx])) ? trim($q['options'][$correctIdx]) : '';

            // Check if user answer matches any form of the correct answer
            if ($userAns !== '' && (
                ($rightAns1 !== '' && strcasecmp($userAns, $rightAns1) === 0) ||
                ($rightAns2 !== '' && strcasecmp($userAns, $rightAns2) === 0) ||
                ($rightAns3 !== '' && strcasecmp($userAns, $rightAns3) === 0)
            )) {
                $correct++;
            } else {
                $wrongIds[] = $i + 1;
            }
        }

        $total  = count($questions);
        $score  = $total > 0 ? round(($correct / $total) * 100) : 0;
        $passed = $score >= 70;

        // --- POINTS SYSTEM: 5 points per correct answer ---
        $pointsEarned = $correct * 5;
        if ($pointsEarned > 0) {
            $studentProfile = StudentProfile::where('user_id', $studentUser->id)->first();
            if ($studentProfile) {
                $studentProfile->increment('total_points', $pointsEarned);

                $points = $studentProfile->total_points;
                if ($points >= 5000) $rank = 'Master';
                elseif ($points >= 3001) $rank = 'Expert';
                elseif ($points >= 1501) $rank = 'Scholar';
                elseif ($points >= 501) $rank = 'Explorer';
                else $rank = 'Beginner';

                $studentProfile->update(['current_level' => $rank]);
            }
        }

        $subjectId = DB::table('external_topics')->where('id', $lesson->topic_id)->value('subject_id');

        DB::table('quiz_performance')->insert([
            'student_id'         => $studentUser->id,
            'lesson_id'          => $lessonId,
            'topic_id'           => $lesson->topic_id,
            'subject_id'         => $subjectId,
            'score'              => $score,
            'total_questions'    => $total,
            'correct_answers'    => $correct,
            'wrong_answers'      => $total - $correct,
            'wrong_question_ids' => json_encode($wrongIds),
            'passed'             => $passed,
            'completed_at'       => now(),
            'attempt_number'     => DB::table('quiz_performance')->where('student_id', $studentUser->id)->where('lesson_id', $lessonId)->count() + 1,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        UserExternalLessonProgress::updateOrCreate(
            ['user_id' => $studentUser->id, 'lesson_id' => $lessonId],
            ['status' => $passed ? 'completed' : 'in_progress', 'quiz_score' => $score, 'completed_at' => $passed ? now() : null]
        );

        // ── Recalculate subject progress percentage ────────────────────────
        if ($passed) {
            $this->recalcSubjectProgress($studentId, $lesson->topic_id ?? null);
        }

        // --- FIND NEXT LESSON ID IN SEQUENCE ---
        // --- FIXED: Globally sort all lessons across all topics by their topic order and lesson order ---
        $allSubjectLessons = ExternalLesson::join('external_topics', 'external_lessons.topic_id', '=', 'external_topics.id')
            ->where('external_topics.subject_id', $subjectId)
            ->orderBy('external_topics.order_index', 'asc')
            ->orderBy('external_lessons.order_index', 'asc')
            ->select('external_lessons.id')
            ->pluck('id')
            ->toArray();

        $currentIndex = array_search((int)$lessonId, array_map('intval', $allSubjectLessons));
        $nextLessonId = ($currentIndex !== false && isset($allSubjectLessons[$currentIndex + 1])) ? $allSubjectLessons[$currentIndex + 1] : null;

        return response()->json([
            'success'         => true,
            'score'           => $score,
            'correct_answers' => $correct,
            'total_questions' => $total,
            'passed'          => $passed,
            'points_earned'   => $pointsEarned,
            'next_lesson_id'  => $nextLessonId,
            'message'         => $passed ? '🎉 Great job!' : '📚 Keep practicing!',
        ]);
    }
    /**
     * Recalculate and update progress_percentage on user_external_subject_enrollments
     * Called whenever a lesson is marked completed.
     */
    private function recalcSubjectProgress(int $studentId, ?int $topicId): void
    {
        if (!$topicId) return;

        // Find the subject from the topic
        $topic = ExternalTopic::find($topicId);
        if (!$topic) return;
        $subjectId = $topic->subject_id;

        // Count total lessons in this subject (with content)
        $totalLessons = DB::table('external_lessons as l')
            ->join('external_topics as t', 't.id', '=', 'l.topic_id')
            ->where('t.subject_id', $subjectId)
            ->count();

        if ($totalLessons === 0) return;

        // Count completed lessons for this student in this subject
        $completedLessons = DB::table('user_external_lesson_progress as p')
            ->join('external_lessons as l', 'l.id', '=', 'p.lesson_id')
            ->join('external_topics as t', 't.id', '=', 'l.topic_id')
            ->where('p.user_id', $studentId)
            ->where('t.subject_id', $subjectId)
            ->where('p.status', 'completed')
            ->count();

        $percentage = (int) round(($completedLessons / $totalLessons) * 100);

        // Update the enrollment record
        DB::table('user_external_subject_enrollments')
            ->where('user_id', $studentId)
            ->where('external_subject_id', $subjectId)
            ->update([
                'progress_percentage' => $percentage,
                'updated_at'          => now(),
            ]);
    }

}

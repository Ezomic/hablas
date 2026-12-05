<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Languages\GetCurrentLanguage;
use App\Actions\RecordWritingAttempt;
use App\Actions\SelectExerciseForUser;
use App\Concerns\InteractsWithCurrentUser;
use App\Http\Requests\StoreWritingAttemptRequest;
use App\Models\WritingExercise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class WritingExerciseController extends Controller
{
    use InteractsWithCurrentUser;

    public function index(Request $request, GetCurrentLanguage $getCurrentLanguage, SelectExerciseForUser $selectExercise): Response
    {
        $language = $getCurrentLanguage->handle($this->currentUser());

        if ($language === null) {
            return Inertia::render('writing/Index', ['exercise' => null]);
        }

        $exercise = $selectExercise->handle(
            WritingExercise::query()->where('language_id', $language->id),
            $this->currentUser(),
        );

        return Inertia::render('writing/Index', [
            'exercise' => $exercise === null ? null : [
                'id' => $exercise->id,
                'type' => $exercise->type->value,
                'prompt' => $exercise->prompt,
                'template' => $exercise->template,
            ],
        ]);
    }

    public function store(
        StoreWritingAttemptRequest $request,
        WritingExercise $writingExercise,
        RecordWritingAttempt $recordWritingAttempt,
        GetCurrentLanguage $getCurrentLanguage,
    ): JsonResponse {
        $language = $getCurrentLanguage->handle($this->currentUser());

        abort_if($language === null || $writingExercise->language_id !== $language->id, 404);

        $result = $recordWritingAttempt->handle(
            $this->currentUser(),
            $writingExercise,
            $request->string('response')->toString(),
        );

        return response()->json([
            'is_correct' => $result['attempt']->is_correct,
            'milestone' => $result['milestone'],
        ]);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Content\BundleContentExport;
use App\Actions\Content\ExportLearningPath;
use App\Enums\FeedbackScope;
use App\Http\Controllers\Controller;
use App\Models\LearningPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportLearningPathController extends Controller
{
    /**
     * Einen Lernpfad als Content-JSON ausliefern (DEV-1).
     *
     * Die Datei kommt auch dann, wenn sie so nicht wieder hochladbar wäre
     * (E3). Die Warnungen zeigt die Detailansicht vor dem Download an. Mit
     * hochgeladenen Bildern kommt ein ZIP-Bündel statt der JSON-Datei (DEV-14).
     *
     * `?feedback=none|open|all` wählt die Meldungen (#25); ohne Angabe keine.
     */
    public function __invoke(Request $request, LearningPath $learningPath, ExportLearningPath $export, BundleContentExport $bundle): StreamedResponse|BinaryFileResponse
    {
        Gate::authorize('view', $learningPath);

        $validated = $request->validate([
            'feedback' => ['nullable', Rule::enum(FeedbackScope::class)],
        ]);

        $result = $export->handle($learningPath, FeedbackScope::from($validated['feedback'] ?? FeedbackScope::None->value));

        if ($result['media'] !== []) {
            return response()
                ->download($bundle->handle($result['json'], $result['media']), $result['filename'], ['Content-Type' => 'application/zip'])
                ->deleteFileAfterSend();
        }

        return response()->streamDownload(
            function () use ($result): void {
                echo $result['json'];
            },
            $result['filename'],
            ['Content-Type' => 'application/json; charset=UTF-8'],
        );
    }
}

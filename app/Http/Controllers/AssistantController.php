<?php

namespace App\Http\Controllers;

use App\Services\CondoAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssistantController extends Controller
{
    /** Earlier turns kept per conversation: enough for follow-up questions without resending a long transcript. */
    private const HISTORY_TURNS = 20;

    public function show(Request $request, CondoAssistant $assistant): JsonResponse
    {
        return response()->json(['configured' => $assistant->isConfigured(), 'messages' => $request->session()->get('assistant.history', [])]);
    }

    public function ask(Request $request, CondoAssistant $assistant): JsonResponse
    {
        $question = trim($request->validate(['question' => 'required|string|max:2000'])['question']);
        if (! $assistant->isConfigured()) {
            return response()->json(['message' => 'The assistant isn\'t set up yet. An administrator needs to add an Anthropic API key.'], 503);
        }
        $history = $request->session()->get('assistant.history', []);
        // One answer can take several model calls, which outlasts PHP's default 30 second limit.
        set_time_limit(300);

        try {
            $answer = $assistant->answer($request->user(), $history, $question);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The assistant couldn\'t answer right now. Please try again in a minute.'], 502);
        }

        $history = array_slice([...$history, ['role' => 'user', 'text' => $question], ['role' => 'assistant', 'text' => $answer]], -self::HISTORY_TURNS);
        $request->session()->put('assistant.history', $history);

        return response()->json(['answer' => $answer]);
    }

    public function reset(Request $request): JsonResponse
    {
        $request->session()->forget('assistant.history');

        return response()->json(['messages' => []]);
    }
}

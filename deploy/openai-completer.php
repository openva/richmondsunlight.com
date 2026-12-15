<?php

/*
 * A plain way to ask an OpenAI model, for scripts in deploy/ (as BillClause::write() and
 * DayBrief::write() take it): a function that takes the messages and returns the model's text, or
 * null. In production, rs-machine's RsMachine\OpenAiChat does this, and also minds the spend limit.
 *
 *     $complete = require_once __DIR__ . '/openai-completer.php';
 *     $text = $complete($messages);
 */

return function (array $messages, string $model = DayBrief::MODEL): ?string {
    if (!defined('OPENAI_KEY') || OPENAI_KEY === '') {
        fwrite(STDERR, "OPENAI_KEY isn't set.\n");
        return null;
    }
    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . OPENAI_KEY],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $model,
            'messages' => $messages,
            'reasoning_effort' => 'low',
            'max_completion_tokens' => 3000,
        ]),
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        fwrite(STDERR, 'The OpenAI request failed: ' . curl_error($ch) . "\n");
        return null;
    }
    $decoded = json_decode((string) $response, true);
    $text = $decoded['choices'][0]['message']['content'] ?? null;
    if (!is_string($text) || trim($text) === '') {
        fwrite(STDERR, 'OpenAI gave no text: ' . substr((string) $response, 0, 300) . "\n");
        return null;
    }

    return $text;
};

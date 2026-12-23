<?php

declare(strict_types=1);

namespace App;

class AI
{
    private string $apiUrl;
    private string $apiKey;
    private string $model;

    public function __construct()
    {
        $this->apiUrl = AI_API_URL;
        // Keep the full model name as-is (e.g. nvidia/nemotron-3.5-lightning-30b-a3b)
        // NVIDIA API expects the complete model identifier
        $this->model = AI_MODEL;
        // Use NVIDIA API key directly if it starts with nvapi-; otherwise decrypt
        if (str_starts_with(AI_API_KEY, 'nvapi-')) {
            $this->apiKey = AI_API_KEY;
        } else {
            $this->apiKey = \App\Encryption::decrypt(AI_API_KEY);
        }
    }

    public function analyzeError(string $errorMessage): string|bool
    {
        if (!AI_ENABLED) {
            return "AI Analysis is disabled in settings.";
        }

        if (empty($this->apiKey)) {
            return "AI API Key is missing or could not be decrypted. Please check your settings.";
        }

        // Redact potentially sensitive data before sending to a third party
        $errorMessage = $this->redact($errorMessage, defined('AI_REDACT_LEVEL') ? AI_REDACT_LEVEL : 'standard');

        $systemPrompt = "You are an expert in NGINX / APACHE and PHP log analysis with 10+ years of experience in PHP development. "
                      . "Your goal is to provide a concise, actionable analysis for the following error log entry. "
                      . "Identify the cause and suggest a specific fix. Keep your response short and professional.";

        $data = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => "Analyze this error:\n\n" . $errorMessage]
            ],
            'temperature' => 0.3,
            'max_tokens' => 300
        ];

        $ch = curl_init($this->apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log("AI API Request Failed: $error");
            return "Error connecting to AI service.";
        }

        if ($httpCode !== 200) {
            error_log("AI API HTTP Error ($httpCode): $response");
            return "AI Service returned an error. Please check your configuration.";
        }

        $result = json_decode($response, true);
        $content = $result['choices'][0]['message']['content'] ?? null;
        if ($content === null) {
            // NVIDIA API may put the text in reasoning_content
            $content = $result['choices'][0]['message']['reasoning_content'] ?? null;
        }
        return $content ?? "Could not parse AI response.";
    }

    private function redact(string $text, string $level = 'standard'): string
    {
        if ($level === 'none') {
            return $text;
        }

        // IPv4 addresses
        $text = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $text);

        // Absolute filesystem paths
        $text = preg_replace('#/[A-Za-z0-9._/\-]+#', '[path]', $text);

        // Email addresses
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text);

        // Query strings
        $text = preg_replace('/\?[^\s"\'<>]+/', '?[query]', $text);

        // Key/token/password assignments
        $text = preg_replace('/\b(password|passwd|pwd|secret|token|api[_-]?key|key|auth)\s*[:=]\s*\S+/i', '$1=[redacted]', $text);

        // Bearer tokens
        $text = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [redacted]', $text);

        if ($level === 'strict') {
            // Long hex/base64-ish tokens
            $text = preg_replace('/\b[A-Fa-f0-9]{24,}\b/', '[token]', $text);
            $text = preg_replace('/\b[A-Za-z0-9+\/]{32,}={0,2}\b/', '[token]', $text);
            // Phone numbers
            $text = preg_replace('/\b(?:\+?\d[\d\s\-()]{7,}\d)\b/', '[phone]', $text);
            // Hostnames
            $text = preg_replace('/\b(?:[a-z0-9\-]+\.)+[a-z]{2,}\b/i', '[host]', $text);
        }

        return $text;
    }
}

<?php

namespace App\Services;

use App\Config\AppSettings;

class AnalysisService
{
    public function analyze(string $transcript): array
    {
        $provider = AppSettings::get('analysis_provider', 'openai');

        if ($provider === 'gemini') {
            return (new GeminiService())->analyze($transcript);
        }

        return (new OpenAIService())->analyze($transcript);
    }
}

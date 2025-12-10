<?php
// Voice Assistant Plugin Configuration
defined('PLUGINPATH') or exit('No direct script access allowed');

$groq_config = include __DIR__ . '/Config/Groq.php';
$groq_keys = $groq_config['api_keys'] ?? [];

return [
    'use_groq' => $groq_config['use_groq'] ?? true,

    // API Keys Array (automatic rotation when one expires or gets rate limited)
    'groq_api_keys' => $groq_keys,

    'groq_model' => $groq_config['models']['fallback'] ?? 'llama-3.1-70b-versatile', // Recommended Groq model
    'groq_api_url' => $groq_config['base_url'] ?? 'https://api.groq.com/openai/v1/chat/completions',
    'max_tokens' => $groq_config['max_tokens'] ?? 300, // Reduced for more concise responses
    'temperature' => $groq_config['temperature'] ?? 0.7, // For intent parsing (lower = more consistent)
    'refine_temperature' => $groq_config['refine_temperature'] ?? 0.8, // For response refinement (higher = more human-like)
    'fallback_to_regex' => $groq_config['fallback_to_regex'] ?? true, // Fallback to regex parsing if Groq fails

    // Tracking & Analytics Settings
    'enable_tracking' => $groq_config['track_api_usage'] ?? true, // Enable query tracking and analytics
    'enable_cache' => true, // Enable query caching for faster responses
    'cache_ttl_data' => 3600, // Cache TTL for data queries (1 hour in seconds)
    'cache_ttl_count' => 300, // Cache TTL for count queries (5 minutes in seconds)
    'track_api_usage' => $groq_config['track_api_usage'] ?? true, // Track Groq API usage and costs

    // Pattern Learning Settings
    'enable_pattern_learning' => true, // Enable automatic pattern learning from successful queries
    'pattern_min_success_rate' => 0.80, // Minimum success rate (80%) to use a pattern
    'pattern_min_usage' => 2, // Minimum usage count before pattern is trusted
];

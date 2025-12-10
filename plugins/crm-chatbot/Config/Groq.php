<?php

// Groq configuration loader for the CRM chatbot plugin.
// Reads keys and model preferences from environment variables.

defined('PLUGINPATH') or exit('No direct script access allowed');

// Use CodeIgniter's env() helper which properly reads from .env file
$primary = function_exists('env') ? (env('GROQ_MODEL_PRIMARY') ?: 'llama-3.3-70b-versatile') : (getenv('GROQ_MODEL_PRIMARY') ?: 'llama-3.3-70b-versatile');
$fallback = function_exists('env') ? (env('GROQ_MODEL_FALLBACK') ?: 'llama-3.1-8b-instant') : (getenv('GROQ_MODEL_FALLBACK') ?: 'llama-3.1-8b-instant');
$baseUrl = function_exists('env') ? (env('GROQ_API_URL') ?: 'https://api.groq.com/openai/v1') : (getenv('GROQ_API_URL') ?: 'https://api.groq.com/openai/v1');

// Support single key (GROQ_API_KEY) or comma-separated list (GROQ_API_KEYS)
// Use CodeIgniter's env() helper which properly reads from .env file
$rawKeys = function_exists('env') ? (env('GROQ_API_KEYS') ?: env('GROQ_API_KEY') ?: '') : (getenv('GROQ_API_KEYS') ?: getenv('GROQ_API_KEY') ?: '');
$apiKeys = array_values(array_filter(array_map('trim', explode(',', $rawKeys))));

return [
    'use_groq'   => true,
    'api_keys'   => $apiKeys,
    'models'     => [
        'primary'  => $primary,
        'fallback' => $fallback,
    ],
    'base_url'   => $baseUrl,
    'max_tokens' => (int) (function_exists('env') ? (env('GROQ_MAX_TOKENS') ?: 300) : (getenv('GROQ_MAX_TOKENS') ?: 300)),
    'temperature' => (float) (function_exists('env') ? (env('GROQ_TEMPERATURE') ?: 0.7) : (getenv('GROQ_TEMPERATURE') ?: 0.7)),
    'refine_temperature' => (float) (function_exists('env') ? (env('GROQ_REFINE_TEMPERATURE') ?: 0.8) : (getenv('GROQ_REFINE_TEMPERATURE') ?: 0.8)),
    'fallback_to_regex' => true,
    'track_api_usage'   => true,
];


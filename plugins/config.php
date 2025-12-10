<?php
/**
 * Voice Agent Plugin Configuration
 */

// Prevent direct access
if (!defined('PLUGINPATH')) {
    exit('No direct script access allowed');
}

// Helper function to safely get env var
function get_env_var($name, $default = '') {
    $value = getenv($name);
    return $value !== false ? $value : $default;
}

return [
    // Backend voice agent service URL
    'backend_url' => get_env_var('VOICEAGENT_BACKEND_URL', 'http://localhost:5000'),
    
    // API key for backend authentication (optional)
    'api_key' => get_env_var('VOICEAGENT_API_KEY', ''),
    
    // RISE CRM URL
    'crm_url' => get_env_var('RISE_CRM_URL', 'https://crm.fascai.com'),
    
    // RISE CRM API Key
    'rise_api_key' => get_env_var('RISE_CRM_API_KEY', ''),
    
    // Audio settings
    'audio_format' => 'wav',
    'audio_sample_rate' => 16000,
    'max_audio_duration' => 30,
    
    // Feature flags
    'enable_invoice_count' => true,
    'enable_contact_lookup' => true,
    'enable_task_creation' => true,
];

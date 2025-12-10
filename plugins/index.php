<?php
/**
 * Plugin Name: Voice Agent Pro
 * Plugin URL: https://crm.fascai.com
 * Description: Voice-powered CRM assistant using AI for natural language queries and commands
 * Version: 1.0.2
 * Requires at least: 3.9.4
 * Author: Abhishek Kumar Jha
 * Author URL: https://crm.fascai.com
 */

// Prevent direct access
defined('PLUGINPATH') or exit('No direct script access allowed');

// Plugin metadata
$plugin_info = [
    'name' => 'Voice Agent Pro',
    'version' => '1.0.2',
    'author' => 'Abhishek Kumar Jha',
    'description' => 'Voice-powered CRM assistant using AI for natural language queries',
    'compatible_version' => '3.9.4',
];

// Register hooks only if function exists - only on logged-in pages
if (function_exists('register_hook')) {
    register_hook('app_hook_layout_main_view_extension', 'voiceagent_dashboard_hook');
}

/**
 * Add voice UI to dashboard (only for logged-in users)
 */
function voiceagent_dashboard_hook() {
    // Check if user is logged in
    try {
        $users_model = model("App\Models\Users_model", false);
        $login_user_id = $users_model ? $users_model->login_user_id() : null;
        
        // Don't show if user is not logged in
        if (!$login_user_id) {
            return;
        }
    } catch (Exception $e) {
        // If model fails, don't show widget
        return;
    }
    
    // Don't show on signin/signup pages
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $current_page = strtolower($uri);
    
    if (strpos($current_page, 'signin') !== false || 
        strpos($current_page, 'signup') !== false ||
        strpos($current_page, '/signin') !== false ||
        strpos($current_page, '/signup') !== false) {
        return;
    }
    
    $view_file = __DIR__ . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'voice_ui.php';
    if (file_exists($view_file) && is_readable($view_file)) {
        @include $view_file;
    }
}

/**
 * Handle AJAX requests from frontend
 */
if (isset($_POST['action']) && $_POST['action'] === 'voiceagent_process') {
    header('Content-Type: application/json');
    
    try {
        $config_file = __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
        if (!file_exists($config_file)) {
            throw new Exception('Config file not found');
        }
        
        $config = @include $config_file;
        if (!is_array($config)) {
            $config = ['backend_url' => 'http://localhost:5000', 'api_key' => ''];
        }
        
        $audio_data = null;
        
        // Handle audio file upload
        if (isset($_FILES['audio']) && $_FILES['audio']['error'] === UPLOAD_ERR_OK) {
            $audio_data = @file_get_contents($_FILES['audio']['tmp_name']);
        } elseif (isset($_POST['audio_data'])) {
            $audio_data = @base64_decode($_POST['audio_data']);
        }
        
        if (!$audio_data) {
            echo json_encode([
                'success' => false,
                'error' => 'No audio data received'
            ]);
            exit;
        }
        
        // Forward to backend service
        $response = forward_to_backend($audio_data, $config);
        echo json_encode($response);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'error' => 'Error: ' . $e->getMessage()
        ]);
        exit;
    } catch (Error $e) {
        echo json_encode([
            'success' => false,
            'error' => 'Fatal error: ' . $e->getMessage()
        ]);
        exit;
    }
}

/**
 * Forward audio to backend voice agent service
 */
function forward_to_backend($audio_data, $config) {
    if (!function_exists('curl_init')) {
        return [
            'success' => false,
            'error' => 'cURL extension is not available'
        ];
    }
    
    $backend_url = isset($config['backend_url']) && !empty($config['backend_url']) 
        ? $config['backend_url'] 
        : 'http://localhost:5000';
    
    $backend_endpoint = rtrim($backend_url, '/') . '/process-voice';
    
    // Use CURLFile for proper file upload
    $temp_file = @tempnam(sys_get_temp_dir(), 'voice_');
    if (!$temp_file) {
        return [
            'success' => false,
            'error' => 'Could not create temporary file'
        ];
    }
    
    @file_put_contents($temp_file, $audio_data);
    
    if (class_exists('CURLFile')) {
        $cfile = new CURLFile($temp_file, 'audio/wav', 'voice.wav');
        $post_data = ['audio' => $cfile];
    } else {
        // Fallback for older PHP
        $post_data = [
            'audio' => '@' . $temp_file . ';type=audio/wav'
        ];
    }
    
    $ch = @curl_init();
    if (!$ch) {
        @unlink($temp_file);
        return [
            'success' => false,
            'error' => 'Could not initialize cURL'
        ];
    }
    
    curl_setopt($ch, CURLOPT_URL, $backend_endpoint);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    
    if (isset($config['api_key']) && !empty($config['api_key'])) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-API-Key: ' . $config['api_key']
        ]);
    }
    
    $response = @curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    @curl_close($ch);
    
    // Clean up temp file
    if (file_exists($temp_file)) {
        @unlink($temp_file);
    }
    
    if ($error) {
        return [
            'success' => false,
            'error' => 'Backend connection error: ' . $error
        ];
    }
    
    if ($http_code !== 200) {
        return [
            'success' => false,
            'error' => 'Backend returned error code: ' . $http_code . '. Response: ' . substr($response, 0, 200)
        ];
    }
    
    $result = @json_decode($response, true);
    
    if (!$result || json_last_error() !== JSON_ERROR_NONE) {
        return [
            'success' => false,
            'error' => 'Invalid response from backend: ' . substr($response, 0, 200)
        ];
    }
    
    return [
        'success' => true,
        'text' => isset($result['text']) ? $result['text'] : '',
        'audio_url' => isset($result['audio_url']) ? $result['audio_url'] : '',
        'crm_data' => isset($result['crm_data']) ? $result['crm_data'] : null
    ];
}

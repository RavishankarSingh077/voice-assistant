<?php
/**
 * Plugin Name: CRM Voice Assistant
 * Plugin URL: https://crm.fascai.com
 * Description: Voice-powered CRM assistant using AI for natural language queries and commands
 * Version: 1.0.0
 * Requires at least: 3.9.4
 * Author: Fasc AI
 * Author URL: https://crm.fascai.com
 */

// Prevent direct access
defined('PLUGINPATH') or exit('No direct script access allowed');

// Plugin metadata
$plugin_info = [
    'name' => 'CRM Voice Assistant',
    'version' => '1.0.0',
    'author' => 'Fasc AI',
    'description' => 'Voice-powered CRM assistant using AI for natural language queries and commands',
    'compatible_version' => '3.9.4',
];

// Register hook to inject voice assistant widget - only on logged-in pages
// Only register if we're not in installation mode
if (!defined('PLUGIN_INSTALL_MODE')) {
    if (function_exists('register_hook')) {
        register_hook('app_hook_layout_main_view_extension', 'voice_assistant_hook');
    } else {
        // Fallback: register directly if register_hook doesn't exist
        if (function_exists('app_hooks')) {
            app_hooks()->add_action('app_hook_layout_main_view_extension', 'voice_assistant_hook');
        }
    }
}

/**
 * Inject voice assistant widget into dashboard (only for logged-in users)
 */
function voice_assistant_hook() {
    // Check if user is logged in
    try {
        if (!function_exists('model')) {
            return;
        }
        
        $users_model = model("App\Models\Users_model", false);
        if (!$users_model) {
            return;
        }
        
        $login_user_id = $users_model->login_user_id();
        
        // Don't show if user is not logged in
        if (!$login_user_id) {
            return;
        }
    } catch (Exception $e) {
        // If model fails, don't show widget
        return;
    } catch (Error $e) {
        // If any error occurs, don't show widget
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
    
    // Show the voice assistant widget
    $view_file = __DIR__ . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'voice_widget.php';
    if (file_exists($view_file) && is_readable($view_file)) {
        include $view_file;
    }
}

/**
 * Register installation hook
 */
if (function_exists('register_installation_hook') && !defined('PLUGIN_INSTALL_MODE')) {
    register_installation_hook('crm-chatbot', 'voice_assistant_install');
}

function voice_assistant_install() {
    // Create necessary database tables or settings if needed
    // This runs when plugin is installed
    // No action needed for this plugin
    return true;
}

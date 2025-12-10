<?php
// Prevent direct access
defined('PLUGINPATH') or exit('No direct script access allowed');
?>

<!-- Voice Assistant Widget -->
<div id="voice-assistant-container" class="voice-assistant-widget" style="position: fixed; bottom: 20px; right: 20px; width: 380px; max-height: 80vh; background: #fff; border-radius: 12px; box-shadow: 0 6px 20px rgba(0,0,0,0.2); z-index: 9999; display: none; flex-direction: column; font-family: 'Urbanist', sans-serif;">
    <!-- Header -->
    <div class="voice-header" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 18px; border-radius: 12px 12px 0 0; display: flex; justify-content: space-between; align-items: center;">
        <div>
            <h4 style="margin: 0; font-size: 18px; font-weight: 600; display: flex; align-items: center;">
                <i class="fi fi-rr-microphone" style="margin-right: 10px; font-size: 20px;"></i> Voice Assistant
            </h4>
            <small style="opacity: 0.9; font-size: 12px;">Ask me anything about your CRM</small>
        </div>
        <button id="voice-close-btn" style="background: transparent; border: none; color: white; font-size: 24px; cursor: pointer; padding: 0; width: 32px; height: 32px; line-height: 1;">&times;</button>
    </div>
    
    <!-- Listening Indicator -->
    <div id="voice-listening-indicator" style="display: none; padding: 12px 18px; background: #ff4444; color: white; text-align: center; border-radius: 0;">
        <i class="fa fa-circle" style="color: #fff; animation: pulse 1.5s infinite; margin-right: 8px;"></i>
        <span id="listening-text" style="font-weight: 500;">Listening...</span>
    </div>

    <!-- Messages Area -->
    <div id="voice-messages" style="flex: 1; overflow-y: auto; padding: 18px; max-height: 380px; background: #f8f9fa;">
        <div class="voice-message bot-message" style="background: #e9ecef; padding: 12px; border-radius: 10px; margin-bottom: 12px;">
            <p style="margin: 0; font-size: 14px; color: #333; line-height: 1.5;">
                👋 Hello! I'm your Voice Assistant. You can ask me
            </p>
        </div>
    </div>

    <!-- Input Area -->
    <div class="voice-input-area" style="padding: 18px; border-top: 1px solid #e0e0e0; background: white; border-radius: 0 0 12px 12px;">
        <div style="display: flex; gap: 10px; align-items: center;">
            <input type="text" id="voice-input" placeholder="Type or click mic to speak..." 
                   style="flex: 1; padding: 12px; border: 2px solid #ddd; border-radius: 8px; font-size: 14px; outline: none; transition: border-color 0.3s;">
            <button id="voice-mic-btn" style="background: #dc3545; color: white; border: none; padding: 12px 16px; border-radius: 8px; cursor: pointer; font-size: 18px; min-width: 50px; transition: background 0.3s; position: relative;" title="Start Voice Recording">
                <i class="fi fi-rr-microphone" id="voice-mic-icon"></i>
                <span id="voice-listening-dot" style="position: absolute; top: 8px; right: 8px; width: 8px; height: 8px; background: #28a745; border-radius: 50%; display: none; animation: pulse 1.5s infinite;"></span>
            </button>
            <button id="voice-send-btn" style="background: #667eea; color: white; border: none; padding: 12px 20px; border-radius: 8px; cursor: pointer; font-size: 14px; font-weight: 500; transition: background 0.3s;">
                <i class="fa fa-paper-plane"></i> Send
            </button>
        </div>
    </div>
</div>

<!-- Toggle Button with Microphone Icon -->
<button id="voice-toggle-btn" style="position: fixed; bottom: 20px; right: 20px; width: 64px; height: 64px; border-radius: 50%; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border: none; box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4); cursor: pointer; z-index: 9998; display: flex; align-items: center; justify-content: center; font-size: 28px; transition: all 0.3s ease;">
    <i class="fi fi-rr-microphone" id="voice-toggle-icon"></i>
</button>

<!-- Load CSS -->
<link rel="stylesheet" href="<?php echo base_url('plugins/crm-chatbot/assets/css/voice.css'); ?>">

<!-- Load JavaScript -->
<script src="<?php echo base_url('plugins/crm-chatbot/assets/js/voice.js'); ?>"></script>

<script>
// Initialize voice assistant
document.addEventListener('DOMContentLoaded', function() {
    if (typeof VoiceAssistant !== 'undefined') {
        VoiceAssistant.init();
    } else {
        console.error('VoiceAssistant not loaded');
    }
});
</script>


<?php

namespace App\Controllers;

use Plugins\CrmChatbot\Models\Chatbot_model;

class Chatbot extends Security_Controller {

    private $groq_config;
    private $use_groq = false;
    private $query_tracker_enabled = true;
    private $cache_enabled = true;
    private $pattern_learning_enabled = true;
    private $start_time;
    private $current_query_id = null;
    private $current_method_used = null;

    function __construct() {
        // Initialize defaults first
        $this->use_groq = false;
        $this->groq_config = array();
        
        // Check if this is an AJAX request
        $is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
        
        // For AJAX requests, skip parent constructor redirect - we'll handle auth in process_message
        if ($is_ajax) {
        try {
                // Call parent but with redirect=false to prevent redirects
                parent::__construct(false);
        } catch (\Exception $e) {
            // Log but don't fail - we'll handle auth in process_message
                error_log('Chatbot parent constructor error (AJAX): ' . $e->getMessage());
        } catch (\Error $e) {
            // Log but don't fail
                error_log('Chatbot parent constructor fatal error (AJAX): ' . $e->getMessage());
            } catch (\Throwable $e) {
                // Catch any other throwable
                error_log('Chatbot parent constructor throwable (AJAX): ' . $e->getMessage());
            }
        } else {
            // For non-AJAX requests, use normal behavior
            try {
                parent::__construct(true);
            } catch (\Exception $e) {
                error_log('Chatbot parent constructor error: ' . $e->getMessage());
            } catch (\Error $e) {
            error_log('Chatbot parent constructor fatal error: ' . $e->getMessage());
            }
        }
        
        // Load Groq configuration AFTER parent constructor
        try {
            // Try to define PLUGINPATH if not defined
            if (!defined('PLUGINPATH')) {
                if (defined('ROOTPATH')) {
                    define('PLUGINPATH', ROOTPATH . 'plugins/');
                    error_log('Chatbot constructor: Defined PLUGINPATH as: ' . PLUGINPATH);
                } else {
                    error_log('Chatbot constructor: PLUGINPATH and ROOTPATH not defined');
                return;
                }
            }
            
            $config_file = PLUGINPATH . 'crm-chatbot/config.php';
            error_log('Chatbot constructor: Looking for config at: ' . $config_file);
            
            if (file_exists($config_file)) {
                try {
                    $this->groq_config = include $config_file;
                    $this->use_groq = $this->groq_config['use_groq'] ?? false;
                    error_log('Chatbot constructor: Config loaded, use_groq: ' . ($this->use_groq ? 'true' : 'false'));
                    error_log('Chatbot constructor: Has primary key: ' . (!empty($this->groq_config['groq_api_key']) ? 'yes' : 'no'));
                    error_log('Chatbot constructor: Has keys array: ' . (!empty($this->groq_config['groq_api_keys']) && is_array($this->groq_config['groq_api_keys']) ? 'yes (' . count($this->groq_config['groq_api_keys']) . ' keys)' : 'no'));
                } catch (\Exception $e) {
                    error_log('Error loading Groq config: ' . $e->getMessage());
                    error_log('Error trace: ' . $e->getTraceAsString());
                } catch (\Error $e) {
                    error_log('Fatal error loading Groq config: ' . $e->getMessage());
                }
            } else {
                error_log('Chatbot constructor: Config file not found at: ' . $config_file);
            }
        } catch (\Exception $e) {
            error_log('Chatbot constructor error: ' . $e->getMessage());
            error_log('Chatbot constructor error trace: ' . $e->getTraceAsString());
        } catch (\Error $e) {
            error_log('Chatbot constructor fatal error: ' . $e->getMessage());
        }
    }
    
    /**
     * Default index method (required for routing)
     */
    function index() {
        header('Content-Type: application/json');
        echo json_encode(array(
            "success" => false,
            "response" => "Please use the process_message endpoint."
        ));
        exit();
    }
    
    /**
     * Test endpoint to verify controller is accessible
     */
    function test() {
        // Register shutdown function to catch errors
        register_shutdown_function(function() {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR])) {
                header('Content-Type: application/json');
                echo json_encode(array(
                    "success" => false,
                    "error" => "Fatal error: " . $error['message'] . " in " . basename($error['file']) . " line " . $error['line']
                ));
                exit();
            }
        });
        
        header('Content-Type: application/json');
        
        try {
            $response = array(
                "success" => true,
                "message" => "Chatbot controller is working!",
                "login_user_id" => isset($this->login_user) && isset($this->login_user->id) ? $this->login_user->id : 'not set',
                "groq_enabled" => isset($this->use_groq) ? $this->use_groq : false,
                "config_loaded" => !empty($this->groq_config),
                "request_available" => isset($this->request),
                "users_model_available" => isset($this->Users_model)
            );
            echo json_encode($response);
        } catch (Exception $e) {
            echo json_encode(array(
                "success" => false,
                "error" => "Exception: " . $e->getMessage()
            ));
        } catch (Error $e) {
            echo json_encode(array(
                "success" => false,
                "error" => "Fatal error: " . $e->getMessage()
            ));
        }
        exit();
    }

    /**
     * Simple stats endpoint (JSON) for monitoring
     */
    function stats() {
        try {
            $model = new Chatbot_model();
            [$patternHits, $total] = $model->pattern_hit_rate();
            $summary = $model->stats_summary();
            $failures = $model->recent_failures(10);
            $data = [
                'pattern_rate' => $total ? round($patternHits / $total * 100, 2) : 0,
                'summary' => $summary,
                'failures' => $failures,
            ];

            // If JSON requested explicitly
            if ($this->request && $this->request->isAJAX()) {
                return $this->response->setJSON($data);
            }

            echo view('plugins/crm-chatbot/Views/chatbot/stats', $data);
        } catch (\Throwable $e) {
            if ($this->request && $this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'error' => $e->getMessage()]);
            }
            echo "Error: " . esc($e->getMessage());
        }
    }

    /**
     * Process chat message and return response
     */
    function process_message() {
        // CRITICAL: Register shutdown function FIRST - before ANYTHING else
        // This will catch fatal errors even if they happen before we can log
        register_shutdown_function(function() {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR])) {
                // Clear any output
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                
                if (!headers_sent()) {
                    header('Content-Type: application/json');
                    header('HTTP/1.1 500 Internal Server Error');
                }
                
                $error_response = json_encode(array(
                    "success" => false,
                    "response" => "Sorry, I encountered a fatal error. Please try again.",
                    "error_type" => "fatal_error",
                    "error_file" => basename($error['file'] ?? 'unknown'),
                    "error_line" => $error['line'] ?? 0
                ));
                
                echo $error_response;
                flush();
                exit();
            }
        });
        
        // CRITICAL: Set content type and clear output FIRST - before ANYTHING else
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        
        // Prevent any output before JSON
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        // CRITICAL: Set error handler to catch ALL errors
        $old_error_handler = set_error_handler(function($errno, $errstr, $errfile, $errline) {
            error_log("PHP Error [$errno]: $errstr in $errfile on line $errline");
            // Don't return false - we want to handle it ourselves
            return true;
        });
        
        // Use error_log FIRST - works even if CodeIgniter logging fails
        error_log('============================================');
        error_log('Chatbot process_message CALLED - START');
        error_log('POST data: ' . print_r($_POST, true));
        error_log('Request method: ' . ($_SERVER['REQUEST_METHOD'] ?? 'unknown'));
        error_log('PLUGINPATH defined: ' . (defined('PLUGINPATH') ? 'yes (' . PLUGINPATH . ')' : 'no'));
        error_log('use_groq: ' . (isset($this->use_groq) ? ($this->use_groq ? 'true' : 'false') : 'not set'));
        error_log('groq_config: ' . (isset($this->groq_config) && is_array($this->groq_config) ? 'loaded (' . count($this->groq_config) . ' keys)' : 'not loaded'));
        error_log('============================================');
        
        
        // Log the request for debugging - USE ERROR LEVEL SO IT'S ALWAYS LOGGED
        try {
            log_message('error', '============================================');
            log_message('error', 'Chatbot process_message CALLED');
            log_message('error', 'POST data: ' . print_r($_POST, true));
            log_message('error', 'Request method: ' . ($_SERVER['REQUEST_METHOD'] ?? 'unknown'));
            log_message('error', '============================================');
        } catch (\Exception $e) {
            error_log('Failed to use log_message: ' . $e->getMessage());
        }
        
        try {
            // Check if login_user is set - Security_Controller should have set it, but verify
            if (!isset($this->login_user) || !$this->login_user || !isset($this->login_user->id)) {
                // Try to get login user manually as fallback
                try {
                    // Load Users_model if not available
                    if (!isset($this->Users_model)) {
                        try {
                        $this->Users_model = model("App\Models\Users_model");
                        } catch (\Exception $e) {
                            error_log('Failed to load Users_model: ' . $e->getMessage());
                            // Try alternative method
                            if (class_exists('\App\Models\Users_model')) {
                                $this->Users_model = new \App\Models\Users_model();
                            } else {
                                throw new \Exception('Users_model class not found');
                            }
                        }
                    }
                    
                    $login_user_id = $this->Users_model->login_user_id();
                    
                    if (!$login_user_id) {
                        error_log('Chatbot: User not logged in');
                        echo json_encode(array(
                            "success" => false,
                            "response" => "Please login to use the voice assistant."
                        ));
                        exit();
                    }
                    
                    // Get user info
                    $this->login_user = $this->Users_model->get_access_info($login_user_id);
                    
                    // Ensure login_user is an object
                    if (!$this->login_user) {
                        $this->login_user = new \stdClass();
                        $this->login_user->id = $login_user_id;
                    }
                } catch (\Exception $e) {
                    error_log('Error getting login user: ' . $e->getMessage());
                    error_log('Error trace: ' . $e->getTraceAsString());
                    echo json_encode(array(
                        "success" => false,
                        "response" => "Authentication error: " . $e->getMessage() . ". Please login again."
                    ));
                    exit();
                } catch (\Error $e) {
                    error_log('Fatal error getting login user: ' . $e->getMessage());
                    echo json_encode(array(
                        "success" => false,
                        "response" => "System error: " . $e->getMessage() . ". Please try again."
                    ));
                    exit();
                }
            }
            
            $message = '';
            try {
                if (isset($this->request)) {
                    $message = $this->request->getPost("message");
                } else {
                    $message = $_POST['message'] ?? '';
                }
            } catch (\Exception $e) {
                error_log('Error getting POST message: ' . $e->getMessage());
                $message = $_POST['message'] ?? '';
            }
            
            error_log('Chatbot: Message received: ' . substr($message, 0, 100));
            
            if (!$message) {
                log_message('error', 'Chatbot: No message provided');
                echo json_encode(array(
                    "success" => false,
                    "response" => "No message provided"
                ));
                exit();
            }
            
            log_message('debug', 'Chatbot processing message: ' . $message);

            // Short-circuit to CometAgent pipeline (new flow)
            try {
                if (!defined('PLUGINPATH')) {
                    if (defined('ROOTPATH')) {
                        define('PLUGINPATH', ROOTPATH . 'plugins/');
                    }
                }
                $agentPath = PLUGINPATH . 'crm-chatbot/Libraries/CometAgent.php';
                if (file_exists($agentPath)) {
                    require_once $agentPath;
                    if (class_exists('\CometAgent')) {
                        $agent = new \CometAgent();
                        $agentResult = $agent->process_message($message);

                        // Basic logging hook if available
                        if (isset($this->chatbot_model) && method_exists($this, 'log_query_end') && $agentResult) {
                            $methodUsed = $agentResult['method'] ?? 'comet';
                            $responseTime = (microtime(true) - ($this->start_time ?? microtime(true))) * 1000;
                            $this->log_query_end($this->current_query_id, $methodUsed, $responseTime, $agentResult['success'] ?? false);
                        }

                        echo json_encode([
                            "success" => $agentResult['success'] ?? true,
                            "response" => $agentResult['response'] ?? $agentResult,
                            "method_used" => $agentResult['method'] ?? 'comet',
                            "sql" => $agentResult['sql'] ?? null
                        ]);
                        exit();
                    }
                }
            } catch (\Throwable $e) {
                error_log('CometAgent fallback failed: ' . $e->getMessage());
                // fall through to legacy logic
            }
            
            // If pattern matching didn't work, try regex fallback BEFORE Groq
            if (empty($response)) {
                error_log('Pattern Matching failed, trying regex fallback before Groq...');
                try {
                    $regex_response = $this->parse_and_respond($message);
                    // Check if regex returned a valid response (not empty, not null, not the generic help message)
                    if ($regex_response !== null && 
                        $regex_response !== "" && 
                        !empty(trim($regex_response)) && 
                        $regex_response !== "I can help you with information about invoices, clients, projects, tasks, leads, events, expenses, notes, messages, tickets, estimates, proposals, contracts, orders, subscriptions, attendance, leaves, timesheets, announcements, todo, and files. Try asking: 'How many invoices this month?', 'List of tasks', 'Client names', or 'Invoice amounts'") {
                        $response = $regex_response;
                        $this->current_method_used = 'regex';
                        error_log('Regex fallback succeeded! Response: ' . substr($response, 0, 100));
                    } else {
                        error_log('Regex fallback returned empty or invalid response');
                    }
                } catch (\Exception $regex_e) {
                    error_log('Regex fallback exception: ' . $regex_e->getMessage());
                    error_log('Regex fallback exception trace: ' . $regex_e->getTraceAsString());
                } catch (\Error $regex_e) {
                    error_log('Regex fallback fatal error: ' . $regex_e->getMessage());
                    error_log('Regex fallback fatal error trace: ' . $regex_e->getTraceAsString());
                }
            }
            
            // Check if Groq is enabled and we have at least one API key
            $has_api_key = false;
            if (!empty($this->groq_config) && is_array($this->groq_config)) {
                // Check only for groq_api_keys array (new format)
                $has_array = !empty($this->groq_config['groq_api_keys']) && is_array($this->groq_config['groq_api_keys']) && count($this->groq_config['groq_api_keys']) > 0;
                $has_api_key = $has_array;
                
                log_message('debug', 'Chatbot: Groq check - use_groq: ' . ($this->use_groq ? 'true' : 'false') . ', has_array: ' . ($has_array ? 'true (' . count($this->groq_config['groq_api_keys']) . ' keys)' : 'false') . ', has_api_key: ' . ($has_api_key ? 'true' : 'false'));
                error_log('Chatbot: Groq check - use_groq: ' . ($this->use_groq ? 'true' : 'false') . ', has_array: ' . ($has_array ? 'true (' . count($this->groq_config['groq_api_keys']) . ' keys)' : 'false') . ', has_api_key: ' . ($has_api_key ? 'true' : 'false'));
            } else {
                log_message('debug', 'Chatbot: groq_config is empty or not an array');
                error_log('Chatbot: groq_config is empty or not an array');
            }
            
            // ============================================
            // STEP 2: If Pattern Matching Failed, Try Groq (if enabled)
            // ============================================
            if (empty($response) && $this->use_groq && $has_api_key) {
                error_log('============================================');
                error_log('Chatbot: Groq is ENABLED and API keys AVAILABLE');
                error_log('Chatbot: About to call parse_with_groq - THIS WILL TRY TO HIT GROQ API');
                error_log('============================================');
                try {
                    log_message('error', '============================================');
                    log_message('error', 'Chatbot: Groq is ENABLED and API keys AVAILABLE');
                    log_message('error', 'Chatbot: About to call parse_with_groq - THIS WILL TRY TO HIT GROQ API');
                    log_message('error', '============================================');
                } catch (\Exception $e) {
                    // Ignore
                }
                try {
                    // ============================================
                    // PRIMARY APPROACH: Dynamic SQL Generation FIRST
                    // Groq understands ANY user question and generates SQL dynamically
                    // ============================================
                    error_log('============================================');
                    error_log('PRIMARY METHOD: Trying Dynamic SQL Generation FIRST');
                    error_log('User question: ' . $message);
                    error_log('============================================');
                    log_message('error', 'PRIMARY METHOD: Trying Dynamic SQL Generation FIRST');
                    
                    // Try dynamic SQL generation FIRST for ANY database query
                    $this->current_method_used = 'dynamic_sql';
                    $response = $this->try_dynamic_sql_generation($message);
                    
                    if ($response && $response !== "I couldn't process that query." && !empty(trim($response))) {
                        error_log('PRIMARY METHOD SUCCESS: Dynamic SQL generation worked!');
                        log_message('error', 'PRIMARY METHOD SUCCESS: Dynamic SQL generation worked!');
                        // Response is already formatted by try_dynamic_sql_generation
                    } else {
                        error_log('PRIMARY METHOD: Dynamic SQL failed or returned no data, trying predefined intents as fallback...');
                        log_message('error', 'PRIMARY METHOD: Dynamic SQL failed, trying predefined intents...');
                        
                        // Fallback to predefined intents only if dynamic SQL fails
                        $groq_result = $this->parse_with_groq($message);
                        
                        if ($groq_result && isset($groq_result['success']) && $groq_result['success']) {
                            $intent = $groq_result['intent'] ?? 'unknown';
                            $parameters = $groq_result['parameters'] ?? array();
                            
                            if ($intent !== 'unknown' && !empty($intent)) {
                                error_log('FALLBACK: Using predefined intent: ' . $intent);
                                $this->current_method_used = 'predefined';
                                $result = $this->execute_intent($intent, $parameters, true);
                                
                                if ($result && is_array($result) && !empty($result['data'])) {
                                    $response = $this->refine_response_with_groq($message, $result['data'], $intent, $result['page_info'] ?? null);
                                } elseif ($result && !is_array($result) && !empty($result)) {
                                    $page_info = $this->get_page_info_for_intent($intent);
                                    $response = $this->refine_response_with_groq($message, $result, $intent, $page_info);
                                } else {
                                    // Predefined intent also failed, try regex
                                    error_log('FALLBACK: Predefined intent returned no data, trying regex...');
                                    if (isset($this->groq_config) && ($this->groq_config['fallback_to_regex'] ?? true)) {
                                        $response = $this->parse_and_respond($message);
                                    } else {
                                        $response = "I couldn't find any data for that query. Could you try rephrasing your question?";
                                    }
                                }
                            } else {
                                // Intent is unknown, try regex fallback
                                error_log('FALLBACK: Intent is unknown, trying regex...');
                                if (isset($this->groq_config) && ($this->groq_config['fallback_to_regex'] ?? true)) {
                                    $this->current_method_used = 'regex';
                                    $response = $this->parse_and_respond($message);
                                } else {
                                    $response = "I'm having trouble understanding that question. Could you try rephrasing it? For example, try asking 'How many clients do we have?' or 'Show me recent invoices.'";
                                }
                            }
                        } else {
                            // Groq parsing failed, try regex fallback
                            error_log('FALLBACK: Groq parsing failed, trying regex...');
                            if (isset($this->groq_config) && ($this->groq_config['fallback_to_regex'] ?? true)) {
                                $this->current_method_used = 'regex';
                                $response = $this->parse_and_respond($message);
                            } else {
                                $response = "I'm having trouble processing your request right now. Please try again in a moment, or rephrase your question.";
                            }
                        }
                    }
                } catch (\Exception $e) {
                    // If Groq fails, try dynamic SQL first, then regex fallback
                    error_log('Chatbot: Exception in Groq block: ' . $e->getMessage());
                    error_log('Chatbot: Exception file: ' . $e->getFile() . ' line: ' . $e->getLine());
                    log_message('error', 'Chatbot: Exception in Groq block: ' . $e->getMessage());
                    log_message('error', 'Chatbot: Exception file: ' . $e->getFile() . ' line: ' . $e->getLine());
                    log_message('error', 'Chatbot: Exception trace: ' . $e->getTraceAsString());
                    
                    // Try dynamic SQL first
                    try {
                        error_log('Chatbot: Attempting dynamic SQL after Groq exception');
                        log_message('debug', 'Chatbot: Attempting dynamic SQL after Groq exception');
                        $response = $this->try_dynamic_sql_generation($message);
                        if (!$response || $response === "I couldn't process that query." || $response === "No data found for this query.") {
                            // Then try regex fallback
                            error_log('Chatbot: Dynamic SQL failed, attempting regex fallback after Groq exception');
                            log_message('debug', 'Chatbot: Attempting regex fallback after dynamic SQL failed');
                            $response = $this->parse_and_respond($message);
                        }
                    } catch (\Exception $sql_e) {
                        error_log('Chatbot: Dynamic SQL also failed: ' . $sql_e->getMessage());
                    // Try regex fallback
                    try {
                            error_log('Chatbot: Attempting regex fallback after both Groq and dynamic SQL failed');
                            log_message('debug', 'Chatbot: Attempting regex fallback after both failed');
                        $response = $this->parse_and_respond($message);
                        } catch (\Exception $regex_e) {
                            error_log('Chatbot: Regex fallback also failed: ' . $regex_e->getMessage());
                        log_message('error', 'Chatbot: Regex fallback also failed: ' . $regex_e->getMessage());
                            $response = "I encountered an error: " . $regex_e->getMessage() . ". Please try again.";
                    }
                    }
                } catch (\Error $e) {
                    // Fatal errors
                    error_log('Chatbot: Fatal error in Groq block: ' . $e->getMessage());
                    error_log('Chatbot: Fatal error file: ' . $e->getFile() . ' line: ' . $e->getLine());
                    log_message('error', 'Chatbot: Fatal error in Groq block: ' . $e->getMessage());
                    log_message('error', 'Chatbot: Fatal error file: ' . $e->getFile() . ' line: ' . $e->getLine());
                    log_message('error', 'Chatbot: Fatal error trace: ' . $e->getTraceAsString());
                    // Try regex fallback
                    try {
                        error_log('Chatbot: Attempting regex fallback after Groq fatal error');
                        log_message('debug', 'Chatbot: Attempting regex fallback after Groq fatal error');
                        $response = $this->parse_and_respond($message);
                    } catch (\Exception $regex_e) {
                        error_log('Chatbot: Regex fallback also failed: ' . $regex_e->getMessage());
                        log_message('error', 'Chatbot: Regex fallback also failed: ' . $regex_e->getMessage());
                        $response = "I encountered an error: " . $regex_e->getMessage() . ". Please try again.";
                    }
                }
            }
            
            // ============================================
            // STEP 3: If still no response, try Regex Fallback (OFFLINE)
            // ============================================
                if (empty($response)) {
                error_log('============================================');
                error_log('STEP 3: Pattern matching and Groq failed, trying Regex Fallback (OFFLINE)');
                error_log('============================================');
                    $this->current_method_used = 'regex';
                    try {
                        $response = $this->parse_and_respond($message);
                    } catch (\Exception $e) {
                        error_log('Regex parsing error: ' . $e->getMessage());
                        log_message('error', 'Regex parsing error: ' . $e->getMessage());
                        $response = "I encountered an error: " . $e->getMessage() . ". Please try again.";
                    } catch (\Error $e) {
                        error_log('Regex parsing fatal error: ' . $e->getMessage());
                        $response = "I encountered a system error. Please try again.";
                }
            }
            
            // CRITICAL: Ensure we always have a valid response
            if ($response === null || $response === '' || (is_string($response) && empty(trim($response)))) {
                error_log('WARNING: Response is null or empty, setting default message');
                $response = "I'm not sure how to help with that. Try asking about invoices, clients, projects, or tasks.";
            }
            
            // Ensure response is a string
            if (!is_string($response)) {
                error_log('ERROR: Chatbot response is not a string: ' . gettype($response) . ', value: ' . print_r($response, true));
                log_message('error', 'Chatbot response is not a string: ' . gettype($response));
                // Try to convert to string
                if (is_array($response)) {
                    $response = json_encode($response);
                } elseif (is_object($response)) {
                    $response = json_encode($response);
                } else {
                $response = "I encountered an error processing your request. Please try again.";
                }
            }
            
            // Final validation - response MUST be a non-empty string
            if (empty(trim($response))) {
                error_log('FATAL: Response is still empty after all conversions!');
                $response = "I encountered an error processing your request. Please try again.";
            }
            
            error_log('Chatbot final response (first 200 chars): ' . substr($response, 0, 200));
            log_message('debug', 'Chatbot final response: ' . substr($response, 0, 100));
            
            // Track query end
            $response_time = (microtime(true) - $this->start_time) * 1000; // milliseconds
            $success = ($response !== null && 
                       $response !== "I'm not sure how to help with that. Try asking about invoices, clients, projects, or tasks." &&
                       strpos($response, "I encountered an error") === false &&
                       strpos($response, "I couldn't") === false);
            
            try {
            $this->track_query_end($this->current_query_id, $response, $response_time, $this->current_method_used, $success);
            } catch (\Exception $track_e) {
                error_log('Error tracking query end: ' . $track_e->getMessage());
            } catch (\Error $track_e) {
                error_log('Fatal error tracking query end: ' . $track_e->getMessage());
            }
            
            $output = json_encode(array(
                "success" => true,
                "response" => $response,
                "query_id" => $this->current_query_id
            ));
            
            // Check for JSON encoding errors
            if ($output === false) {
                $json_error = json_last_error_msg();
                error_log('JSON encode error: ' . $json_error);
                log_message('error', 'JSON encode error: ' . $json_error);
                $output = json_encode(array(
                    "success" => false,
                    "response" => "Error encoding response. Please try again."
                ));
            }
            
            // Clear any previous output
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            
            error_log('Chatbot sending response: ' . substr($output, 0, 200));
            
            // CRITICAL: Ensure output is sent and script exits
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo $output;
            flush();
            exit();
        } catch (\Exception $e) {
            error_log('============================================');
            error_log('Chatbot Exception Caught: ' . $e->getMessage());
            error_log('File: ' . $e->getFile() . ' Line: ' . $e->getLine());
            error_log('Trace: ' . $e->getTraceAsString());
            error_log('============================================');
            
            try {
            log_message('error', 'Chatbot error: ' . $e->getMessage());
            log_message('error', 'Chatbot error trace: ' . $e->getTraceAsString());
            log_message('error', 'Chatbot error file: ' . $e->getFile() . ' line: ' . $e->getLine());
            } catch (\Exception $log_e) {
                // Ignore logging errors
            }
            
            // Clear any previous output
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            
            // Ensure headers are set
            if (!headers_sent()) {
                header('Content-Type: application/json');
                header('HTTP/1.1 500 Internal Server Error');
            }
            
            // Try to fallback to regex parsing
            $fallback_success = false;
            try {
                $fallback_message = $message ?? '';
                if (!empty($fallback_message)) {
                    $fallback_response = $this->parse_and_respond($fallback_message);
                    if ($fallback_response && 
                        $fallback_response !== "I can help you with information about invoices, clients, projects, tasks, leads, events, expenses, notes, messages, tickets, estimates, proposals, contracts, orders, subscriptions, attendance, leaves, timesheets, announcements, todo, and files. Try asking: 'How many invoices this month?', 'List of tasks', 'Client names', or 'Invoice amounts'") {
                    $output = json_encode(array(
                        "success" => true,
                        "response" => $fallback_response
                    ));
                    echo $output;
                    error_log('Fallback response sent: ' . substr($output, 0, 200));
                        flush();
                    exit();
                    }
                }
            } catch (\Exception $fallback_e) {
                error_log('Fallback also failed: ' . $fallback_e->getMessage());
            }
            
            // Return error message
            $error_message = "Sorry, I encountered an error. Please try again.";
            if (defined('ENVIRONMENT') && ENVIRONMENT === 'development') {
                $error_message = "Error: " . $e->getMessage() . " (File: " . basename($e->getFile()) . " Line: " . $e->getLine() . ")";
            }
            
            $output = json_encode(array(
                "success" => false,
                "response" => $error_message,
                "error_type" => "exception",
                "error_file" => basename($e->getFile()),
                "error_line" => $e->getLine()
            ));
            echo $output;
            error_log('Error response sent: ' . substr($output, 0, 200));
            flush();
            exit();
        } catch (\Error $e) {
            error_log('============================================');
            error_log('Chatbot Fatal Error Caught: ' . $e->getMessage());
            error_log('File: ' . $e->getFile() . ' Line: ' . $e->getLine());
            error_log('Trace: ' . $e->getTraceAsString());
            error_log('============================================');
            
            try {
            log_message('error', 'Chatbot fatal error: ' . $e->getMessage());
            log_message('error', 'Chatbot fatal error trace: ' . $e->getTraceAsString());
            log_message('error', 'Chatbot fatal error file: ' . $e->getFile() . ' line: ' . $e->getLine());
            } catch (\Exception $log_e) {
                // Ignore logging errors
            }
            
            // Clear any previous output
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            
            // Ensure headers are set
            if (!headers_sent()) {
                header('Content-Type: application/json');
                header('HTTP/1.1 500 Internal Server Error');
            }
            
            $output = json_encode(array(
                "success" => false,
                "response" => "Sorry, I encountered a fatal error. Please try again.",
                "error_type" => "fatal_error",
                "error_file" => basename($e->getFile()),
                "error_line" => $e->getLine()
            ));
            echo $output;
            error_log('Fatal error response sent: ' . substr($output, 0, 200));
            flush();
            exit();
        } finally {
            // Restore error handler
            if (isset($old_error_handler) && $old_error_handler !== null) {
                restore_error_handler();
            }
        }
    }

    /**
     * Get page URL for a module
     */
    private function get_page_url($module, $params = array()) {
        try {
            if (!function_exists('get_uri')) {
                return '';
            }
            
            $url_map = array(
                'clients' => 'clients',
                'invoices' => 'invoices',
                'projects' => 'projects',
                'tasks' => 'tasks',
                'leads' => 'leads',
                'events' => 'events',
                'expenses' => 'expenses',
                'notes' => 'notes',
                'messages' => 'messages',
                'tickets' => 'tickets',
                'team' => 'team_members',
                'estimates' => 'estimates',
                'proposals' => 'proposals',
                'contracts' => 'contracts',
                'orders' => 'orders',
                'subscriptions' => 'subscriptions',
                'attendance' => 'attendance',
                'leaves' => 'leaves',
                'timesheets' => 'timesheets',
                'announcements' => 'announcements',
                'todo' => 'todo',
                'files' => 'file_manager',
            );
            
            $uri = $url_map[$module] ?? $module;
            
            // Add specific view if params provided
            if (!empty($params['view_id']) && is_numeric($params['view_id'])) {
                // Invoices use /view/, other modules may vary
                if ($module === 'invoices') {
                    $uri .= '/view/' . intval($params['view_id']);
                } else {
                $uri .= '/view/' . intval($params['view_id']);
                }
            }
            
            return get_uri($uri);
        } catch (Exception $e) {
            log_message('error', 'Error generating page URL: ' . $e->getMessage());
            return '';
        } catch (Error $e) {
            log_message('error', 'Fatal error generating page URL: ' . $e->getMessage());
            return '';
        }
    }
    
    /**
     * Get page info for a module
     */
    private function get_page_info($module, $params = array()) {
        $module_names = array(
            'clients' => 'Clients',
            'invoices' => 'Invoices',
            'projects' => 'Projects',
            'tasks' => 'Tasks',
            'leads' => 'Leads',
            'events' => 'Events',
            'expenses' => 'Expenses',
            'notes' => 'Notes',
            'messages' => 'Messages',
            'tickets' => 'Tickets',
            'team' => 'Team',
            'estimates' => 'Estimates',
            'proposals' => 'Proposals',
            'contracts' => 'Contracts',
            'orders' => 'Orders',
            'subscriptions' => 'Subscriptions',
            'attendance' => 'Attendance',
            'leaves' => 'Leaves',
            'timesheets' => 'Timesheets',
            'announcements' => 'Announcements',
            'todo' => 'Todo',
            'files' => 'Files',
        );
        
        return array(
            'module' => $module_names[$module] ?? ucfirst($module),
            'url' => $this->get_page_url($module, $params)
        );
    }

    /**
     * Parse message using Groq API
     */
    private function parse_with_groq($message) {
        error_log('============================================');
        error_log('Chatbot::parse_with_groq CALLED');
        error_log('Message: ' . substr($message, 0, 100));
        error_log('============================================');
        try {
            log_message('error', '============================================');
            log_message('error', 'Chatbot::parse_with_groq CALLED');
            log_message('error', 'Message: ' . substr($message, 0, 100));
            log_message('error', '============================================');
        } catch (\Exception $e) {
            // Ignore
        }
        
        try {
            // Check if config is loaded
            if (empty($this->groq_config) || !is_array($this->groq_config)) {
                log_message('error', 'Chatbot::parse_with_groq: groq_config is empty or not an array');
                return array('success' => false, 'error' => 'Groq configuration not loaded');
            }
            
            // Check if PLUGINPATH is defined
            if (!defined('PLUGINPATH')) {
                log_message('error', 'Chatbot::parse_with_groq: PLUGINPATH constant not defined');
                return array('success' => false, 'error' => 'PLUGINPATH constant not defined');
            }
            
            $available_queries = array(
                array(
                    'intent' => 'invoice_count',
                    'description' => 'Count of invoices (supports: this month, this year, last month, unpaid, paid)'
                ),
                array(
                    'intent' => 'invoice_total',
                    'description' => 'Total value of invoices (supports: this month, this year)'
                ),
                array(
                    'intent' => 'invoice_list',
                    'description' => 'List of invoices with names and amounts (supports: this month, this year, unpaid, paid, overdue, draft, not_paid, partially_paid, fully_paid, cancelled, by deadline)'
                ),
                array(
                    'intent' => 'invoice_list_by_deadline',
                    'description' => 'List of invoices filtered by due date/deadline (after today, before today)'
                ),
                array(
                    'intent' => 'invoice_list_by_status_count',
                    'description' => 'List of clients with invoices filtered by status and count limit'
                ),
                array(
                    'intent' => 'invoice_total_by_status',
                    'description' => 'Total/sum of invoices filtered by status for all clients'
                ),
                array(
                    'intent' => 'client_count',
                    'description' => 'Total number of clients'
                ),
                array(
                    'intent' => 'client_list',
                    'description' => 'List of client names (supports: by assigned_to)'
                ),
                array(
                    'intent' => 'client_list_by_assigned',
                    'description' => 'List of clients filtered by assigned team member'
                ),
                array(
                    'intent' => 'task_list_by_related',
                    'description' => 'List of tasks/items related to (project, client, contract, expense, invoice, estimate)'
                ),
                array(
                    'intent' => 'project_count',
                    'description' => 'Count of projects (supports: open, closed)'
                ),
                array(
                    'intent' => 'project_list',
                    'description' => 'List of project names (supports: open, closed, completed, hold, cancelled, by type: client_project/internal_project, by assigned_to, by deadline)'
                ),
                array(
                    'intent' => 'project_list_by_type',
                    'description' => 'List of projects filtered by type (client_project, internal_project) with optional aggregation (sum of prices)'
                ),
                array(
                    'intent' => 'project_list_by_status',
                    'description' => 'List of projects filtered by status (open, completed, hold, cancelled)'
                ),
                array(
                    'intent' => 'project_list_by_assigned',
                    'description' => 'List of projects filtered by assigned team member'
                ),
                array(
                    'intent' => 'project_list_by_deadline',
                    'description' => 'List of projects filtered by deadline (after today, before today)'
                ),
                array(
                    'intent' => 'task_info',
                    'description' => 'Information about tasks (supports: my tasks, pending, due today)'
                ),
                array(
                    'intent' => 'task_list',
                    'description' => 'List of task names (supports: my tasks, pending, due today, by client name, by project name, by status, by assigned_to, by deadline)'
                ),
                array(
                    'intent' => 'task_list_by_client',
                    'description' => 'List of tasks filtered by client name (e.g., tasks for "Easy Padhai")'
                ),
                array(
                    'intent' => 'task_list_by_status',
                    'description' => 'List of tasks filtered by status (to do, in progress, done)'
                ),
                array(
                    'intent' => 'task_list_by_assigned',
                    'description' => 'List of tasks filtered by assigned team member'
                ),
                array(
                    'intent' => 'invoice_list_by_client',
                    'description' => 'List of invoices filtered by client name (e.g., invoices for "Easy Padhai")'
                ),
                array(
                    'intent' => 'invoice_total_by_client',
                    'description' => 'Total invoice amount for a specific client'
                ),
                array(
                    'intent' => 'lead_list_by_status',
                    'description' => 'List of leads filtered by status (e.g., "new", "contacted", "qualified", "discussion", "negotiation", "won", "lost")'
                ),
                array(
                    'intent' => 'lead_list_by_source',
                    'description' => 'List of leads filtered by source (google, facebook, twitter, youtube, other)'
                ),
                array(
                    'intent' => 'lead_count_by_source',
                    'description' => 'Count of leads filtered by source (google, facebook, twitter, youtube, other)'
                ),
                // Phase 1: New modules
                array(
                    'intent' => 'lead_count',
                    'description' => 'Count of leads (supports: by status, by source)'
                ),
                array(
                    'intent' => 'lead_list',
                    'description' => 'List of lead names'
                ),
                array(
                    'intent' => 'event_list',
                    'description' => 'List of events (supports: upcoming, today, this week, by date)'
                ),
                array(
                    'intent' => 'expense_total',
                    'description' => 'Total expenses (supports: this month, this year, by category)'
                ),
                array(
                    'intent' => 'expense_list',
                    'description' => 'List of expenses with amounts'
                ),
                array(
                    'intent' => 'note_count',
                    'description' => 'Count of notes'
                ),
                array(
                    'intent' => 'note_list',
                    'description' => 'List of recent notes'
                ),
                array(
                    'intent' => 'message_count',
                    'description' => 'Count of unread messages'
                ),
                array(
                    'intent' => 'ticket_count',
                    'description' => 'Count of tickets (supports: open, closed, by status)'
                ),
                array(
                    'intent' => 'ticket_list',
                    'description' => 'List of tickets with status'
                ),
                // Phase 2: Sales modules
                array(
                    'intent' => 'estimate_count',
                    'description' => 'Count of estimates (supports: by status)'
                ),
                array(
                    'intent' => 'estimate_list',
                    'description' => 'List of estimates with amounts'
                ),
                array(
                    'intent' => 'proposal_count',
                    'description' => 'Count of proposals (supports: by status)'
                ),
                array(
                    'intent' => 'proposal_list',
                    'description' => 'List of proposals with status'
                ),
                array(
                    'intent' => 'contract_count',
                    'description' => 'Count of contracts'
                ),
                array(
                    'intent' => 'contract_list',
                    'description' => 'List of contracts with expiry dates'
                ),
                array(
                    'intent' => 'order_count',
                    'description' => 'Count of orders (supports: by status)'
                ),
                array(
                    'intent' => 'order_list',
                    'description' => 'List of orders with status'
                ),
                array(
                    'intent' => 'subscription_count',
                    'description' => 'Count of subscriptions (supports: active)'
                ),
                array(
                    'intent' => 'subscription_list',
                    'description' => 'List of subscriptions with amounts'
                ),
                // Phase 3: Team modules
                array(
                    'intent' => 'attendance_list',
                    'description' => 'List of attendance (supports: today, by date, by member)'
                ),
                array(
                    'intent' => 'leave_count',
                    'description' => 'Count of leaves (supports: pending, approved, by status)'
                ),
                array(
                    'intent' => 'leave_list',
                    'description' => 'List of leaves with dates'
                ),
                array(
                    'intent' => 'timesheet_hours',
                    'description' => 'Hours logged in timesheets (supports: this week, this month, by project)'
                ),
                // Phase 4: Other modules
                array(
                    'intent' => 'announcement_list',
                    'description' => 'List of recent announcements'
                ),
                array(
                    'intent' => 'todo_list',
                    'description' => 'List of todo items (supports: pending, completed)'
                ),
                array(
                    'intent' => 'file_count',
                    'description' => 'Count of files'
                )
            );
            
            $groq_file = PLUGINPATH . 'crm-chatbot/libraries/Groq_api.php';
            log_message('debug', 'Chatbot::parse_with_groq: Looking for Groq library at: ' . $groq_file);
            
            if (!file_exists($groq_file)) {
                log_message('error', 'Chatbot::parse_with_groq: Groq library file not found at: ' . $groq_file);
                return array('success' => false, 'error' => 'Groq library not found at: ' . $groq_file);
            }
            
            require_once $groq_file;
            
            if (!class_exists('Groq_api')) {
                log_message('error', 'Chatbot::parse_with_groq: Groq_api class not found after require');
                return array('success' => false, 'error' => 'Groq_api class not found');
            }
            
            log_message('error', 'Chatbot::parse_with_groq: About to instantiate Groq_api');
            log_message('error', 'Chatbot::parse_with_groq: Config keys: ' . (isset($this->groq_config['groq_api_key']) ? 'primary key exists' : 'no primary key') . ', array keys: ' . (isset($this->groq_config['groq_api_keys']) && is_array($this->groq_config['groq_api_keys']) ? count($this->groq_config['groq_api_keys']) : 'none'));
            
            try {
                log_message('error', 'Chatbot::parse_with_groq: Creating new Groq_api instance...');
                $groq = new \Groq_api($this->groq_config);
                log_message('error', 'Chatbot::parse_with_groq: Groq_api instance created successfully');
                
                log_message('error', 'Chatbot::parse_with_groq: About to call parse_query - THIS WILL HIT GROQ API');
                $result = $groq->parse_query($message, $available_queries);
                log_message('error', 'Chatbot::parse_with_groq: parse_query returned, success: ' . (isset($result['success']) && $result['success'] ? 'yes' : 'no'));
                if (isset($result['error'])) {
                    log_message('error', 'Chatbot::parse_with_groq: Error from parse_query: ' . $result['error']);
                }
                return $result;
            } catch (Exception $e) {
                log_message('error', 'Chatbot::parse_with_groq: Exception in Groq_api: ' . $e->getMessage());
                log_message('error', 'Chatbot::parse_with_groq: Exception file: ' . $e->getFile() . ' line: ' . $e->getLine());
                log_message('error', 'Chatbot::parse_with_groq: Exception trace: ' . $e->getTraceAsString());
                return array('success' => false, 'error' => 'Groq API exception: ' . $e->getMessage());
            } catch (Error $e) {
                log_message('error', 'Chatbot::parse_with_groq: Fatal error in Groq_api: ' . $e->getMessage());
                log_message('error', 'Chatbot::parse_with_groq: Fatal error file: ' . $e->getFile() . ' line: ' . $e->getLine());
                log_message('error', 'Chatbot::parse_with_groq: Fatal error trace: ' . $e->getTraceAsString());
                return array('success' => false, 'error' => 'Groq API fatal error: ' . $e->getMessage());
            }
        } catch (Exception $e) {
            log_message('error', 'Groq parse error: ' . $e->getMessage());
            return array('success' => false, 'error' => $e->getMessage());
        }
    }
    
    /**
     * Try dynamic SQL generation for queries that don't match predefined intents
     */
    private function try_dynamic_sql_generation($message) {
        try {
            error_log('============================================');
            error_log('try_dynamic_sql_generation CALLED');
            error_log('Query: ' . substr($message, 0, 50));
            error_log('Pattern learning enabled: ' . ($this->pattern_learning_enabled ? 'YES' : 'NO'));
            error_log('============================================');
            
            // Check cache first
            if ($this->cache_enabled) {
                $cached_response = $this->get_cached_response($message);
                if ($cached_response !== null) {
                    error_log('Cache HIT for query: ' . substr($message, 0, 50));
                    return $cached_response;
                }
                error_log('Cache MISS for query: ' . substr($message, 0, 50));
            }
            
            // Check learned patterns (fast, accurate, no API cost)
            if ($this->pattern_learning_enabled) {
                error_log('Pattern learning is ENABLED - calling match_learned_pattern...');
                $pattern_match = $this->match_learned_pattern($message);
                error_log('Pattern match result: ' . ($pattern_match !== null ? 'MATCHED' : 'NO MATCH'));
                if ($pattern_match !== null) {
                error_log('✓ Pattern MATCHED for query: ' . substr($message, 0, 50));
                $sql = $pattern_match['sql'];
                $module = $pattern_match['module'] ?? 'unknown';
                
                // CRITICAL: Validate pattern SQL for client-specific queries
                $message_lower = strtolower($message);
                if (preg_match('/\b(how many|name|title|list|give|for|we have)\s+(?:projects?|invoices?|tasks?)\s+(?:for|of|we have)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message) ||
                    preg_match('/\b(?:projects?|invoices?|tasks?)\s+(?:for|of|we have)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message) ||
                    preg_match('/["\']?([A-Za-z0-9\s\.]+)["\']?\s+(?:client|has)\s+(?:projects?|invoices?|tasks?)/i', $message) ||
                    preg_match('/\b(?:we have|for)\s+(?:projects?|invoices?|tasks?)\s+(?:for|we have)\s+["\']?([A-Za-z0-9\s\.]+)["\']?\s+client/i', $message)) {
                    // This is a client-specific query - validate SQL has client filter
                    $sql_lower = strtolower($sql);
                    $has_client_join = preg_match('/\bjoin\s+.*clients?\b/i', $sql) || preg_match('/\bclients?\s+.*join\b/i', $sql);
                    $has_client_filter = preg_match('/\blower\s*\(\s*[^)]*company_name[^)]*\)\s+like/i', $sql) || 
                                         preg_match('/company_name\s+like/i', $sql);
                    
                    if (!$has_client_join || !$has_client_filter) {
                        error_log('Pattern SQL VALIDATION FAILED: Client-specific query missing client filter!');
                        error_log('Pattern SQL: ' . $sql);
                        error_log('Falling back to Groq for correct SQL generation');
                        $pattern_match = null; // Force fallback to Groq
                    }
                }
                
                if ($pattern_match !== null) {
                    // Execute pattern SQL
                    error_log('Pattern Matching: Executing SQL for matched pattern');
                    $db_result = $this->execute_dynamic_sql($sql, $module, $message);
                    error_log('Pattern Matching: SQL execution result: ' . ($db_result === false ? 'FALSE' : ($db_result === "No data found for this query." ? 'NO DATA' : 'SUCCESS')));
                    
                    if ($db_result !== false) {
                        error_log('Pattern Matching: SQL executed successfully, db_result type: ' . gettype($db_result) . ', value preview: ' . substr(print_r($db_result, true), 0, 100));
                        
                        // Update pattern usage
                        $this->update_pattern_usage($pattern_match['pattern_id']);
                        
                        // Format and return response (even if "No data found", format it properly)
                        $page_info = $this->get_page_info($module);
                        error_log('Pattern Matching: Calling refine_response_with_groq...');
                        $response = $this->refine_response_with_groq($message, $db_result, 'pattern_match', $page_info);
                        error_log('Pattern Matching: refine_response_with_groq returned, type: ' . gettype($response) . ', empty: ' . (empty($response) ? 'YES' : 'NO'));
                        
                        // CRITICAL: Ensure response is always a valid non-empty string
                        if (!is_string($response) || empty(trim($response))) {
                            error_log('Pattern Matching: WARNING - Response is not valid! Type: ' . gettype($response) . ', Value: ' . substr(print_r($response, true), 0, 200));
                            error_log('Pattern Matching: db_result type: ' . gettype($db_result) . ', is_string: ' . (is_string($db_result) ? 'YES' : 'NO'));
                            
                            // Fallback: use db_result directly (it's already formatted by format_sql_results)
                            if (is_string($db_result) && !empty(trim($db_result))) {
                                $response = $db_result;
                                error_log('Pattern Matching: Using db_result as response: ' . substr($response, 0, 100));
                            } else {
                                // Last resort: format manually
                                error_log('Pattern Matching: Last resort - manual formatting');
                                $response = "Found " . (is_array($db_result) ? count($db_result) : 1) . " result(s).";
                            }
                            
                            // Add page link if available
                            if ($page_info && !empty($page_info['url'])) {
                                $response .= "\n\nPage: " . ($page_info['module'] ?? 'View') . "\n" . $page_info['url'];
                            }
                        }
                        
                        // Final validation - response MUST be a non-empty string
                        if (!is_string($response) || empty(trim($response))) {
                            error_log('Pattern Matching: FATAL ERROR - Response is still invalid after all fallbacks!');
                            $response = "I found the data but encountered an error formatting it. Please try again.";
                        }
                        
                        error_log('Pattern Matching: ✓ SUCCESS - Returning response (first 200 chars): ' . substr($response, 0, 200));
                        
                        // Cache the response
                        if ($this->cache_enabled) {
                            $this->store_cache($message, $response, $sql, $module);
                        }
                        
                        // CRITICAL: Return immediately - don't fall through
                        return $response;
                    }
                    error_log('Pattern Matching: ✗ SQL execution returned FALSE, falling back to Groq');
                }
                } // Close if ($pattern_match !== null) from line 1038
            } else {
                error_log('Pattern learning is DISABLED - skipping pattern matching');
            }
            
            // Pattern matching works OFFLINE - no Groq needed
            // Only Groq API calls require API keys
            // Check if Groq is enabled and we have at least one API key for dynamic SQL generation
            $has_api_key = !empty($this->groq_config['groq_api_key']) || 
                          (!empty($this->groq_config['groq_api_keys']) && is_array($this->groq_config['groq_api_keys']) && count($this->groq_config['groq_api_keys']) > 0);
            
            if (!$this->use_groq || !$has_api_key) {
                error_log('Dynamic SQL: Groq disabled or no API keys - pattern matching already tried, returning null');
                return null; // Pattern matching already tried above, no Groq available
            }
            
            $groq_file = PLUGINPATH . 'crm-chatbot/libraries/Groq_api.php';
            if (!file_exists($groq_file)) {
                error_log('Dynamic SQL: Groq library file not found');
                return null;
            }
            
            require_once $groq_file;
            
            if (!class_exists('Groq_api')) {
                error_log('Dynamic SQL: Groq_api class not found');
                return null;
            }
            
            $groq = new \Groq_api($this->groq_config);
            $schema = $this->get_database_schema();
            
            // Generate SQL
            error_log('============================================');
            error_log('Dynamic SQL: Generating SQL for query: ' . $message);
            error_log('============================================');
            $sql_result = $groq->generate_sql($message, $schema);
            
            if (!$sql_result || !isset($sql_result['success']) || !$sql_result['success']) {
                error_log('Dynamic SQL: SQL generation FAILED - ' . (isset($sql_result['error']) ? $sql_result['error'] : 'unknown error'));
                error_log('Dynamic SQL: Full result: ' . print_r($sql_result, true));
                return null;
            }
            
            $sql = $sql_result['sql'];
            $module = $sql_result['module'] ?? 'unknown';
            error_log('Dynamic SQL: Generated SQL: ' . $sql);
            error_log('Dynamic SQL: Module: ' . $module);
            error_log('Dynamic SQL: Explanation: ' . ($sql_result['explanation'] ?? 'N/A'));
            
            // CRITICAL VALIDATION: Detect if client-specific queries are missing client filter
            $message_lower = strtolower($message);
            $needs_client_filter = false;
            $client_name = null;
            
            // Extract client name from message
            if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                $client_name = strtolower(trim($matches[1]));
            } elseif (preg_match('/\b(how many|name|title|list|give|for)\s+(?:projects?|invoices?|tasks?)\s+(?:for|of|we have)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message, $matches)) {
                $client_name = strtolower(trim($matches[2]));
            } elseif (preg_match('/["\']?([A-Za-z0-9\s\.]+)["\']?\s+(?:client|has)/i', $message, $matches)) {
                $client_name = strtolower(trim($matches[1]));
            }
            
            // Check if this is a client-specific query
            if (preg_match('/\b(how many|name|title|list|give|for)\s+(?:projects?|invoices?|tasks?)\s+(?:for|of|we have)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message) ||
                preg_match('/\b(?:projects?|invoices?|tasks?)\s+(?:for|of)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message) ||
                preg_match('/["\']?([A-Za-z0-9\s\.]+)["\']?\s+(?:client|has)\s+(?:projects?|invoices?|tasks?)/i', $message)) {
                $needs_client_filter = true;
            }
            
            if ($needs_client_filter && $client_name) {
                $sql_lower = strtolower($sql);
                $has_client_join = preg_match('/\bjoin\s+.*clients?\b/i', $sql) || preg_match('/\bclients?\s+.*join\b/i', $sql);
                $has_client_filter = preg_match('/\blower\s*\(\s*[^)]*company_name[^)]*\)\s+like/i', $sql) || 
                                     preg_match('/company_name\s+like/i', $sql) ||
                                     preg_match('/\b' . preg_quote($client_name, '/') . '\b/i', $sql);
                
                // Check if querying wrong table
                $is_querying_wrong_table = false;
                if (preg_match('/\bprojects?\b/i', $message) && preg_match('/\bfrom\s+clients\b/i', $sql) && !preg_match('/\bfrom\s+projects\b/i', $sql)) {
                    $is_querying_wrong_table = true;
                } elseif (preg_match('/\binvoices?\b/i', $message) && preg_match('/\bfrom\s+clients\b/i', $sql) && !preg_match('/\bfrom\s+invoices\b/i', $sql)) {
                    $is_querying_wrong_table = true;
                }
                
                // Check if missing client filter (querying all records instead of filtered)
                $is_missing_filter = false;
                if (preg_match('/\bprojects?\b/i', $message)) {
                    // For projects: should have JOIN with clients AND client filter
                    if (!preg_match('/\bfrom\s+projects\b/i', $sql) || (!$has_client_join && !$has_client_filter)) {
                        $is_missing_filter = true;
                    }
                } elseif (preg_match('/\binvoices?\b/i', $message)) {
                    // For invoices: should have JOIN with clients AND client filter
                    if (!preg_match('/\bfrom\s+invoices\b/i', $sql) || (!$has_client_join && !$has_client_filter)) {
                        $is_missing_filter = true;
                    }
                }
                
                if ($is_querying_wrong_table || $is_missing_filter) {
                    error_log('Dynamic SQL: ERROR - Client-specific query is missing client filter or querying wrong table!');
                    error_log('Dynamic SQL: User asked: ' . $message);
                    error_log('Dynamic SQL: Client name extracted: ' . $client_name);
                    error_log('Dynamic SQL: Generated SQL: ' . $sql);
                    error_log('Dynamic SQL: Has client JOIN: ' . ($has_client_join ? 'YES' : 'NO'));
                    error_log('Dynamic SQL: Has client filter: ' . ($has_client_filter ? 'YES' : 'NO'));
                    error_log('Dynamic SQL: Querying wrong table: ' . ($is_querying_wrong_table ? 'YES' : 'NO'));
                    error_log('Dynamic SQL: Missing filter: ' . ($is_missing_filter ? 'YES' : 'NO'));
                    
                    // Build corrected message with explicit instructions
                    $entity = 'projects';
                    if (preg_match('/\binvoices?\b/i', $message)) {
                        $entity = 'invoices';
                    } elseif (preg_match('/\btasks?\b/i', $message)) {
                        $entity = 'tasks';
                    }
                    
                    $corrected_message = $message . ' [CRITICAL: Query the ' . strtoupper($entity) . ' table, NOT the clients table. You MUST JOIN with clients table using client_id and filter by client name using LOWER(company_name) LIKE \'%' . $client_name . '%\'. Do NOT return all ' . $entity . ', only ' . $entity . ' for this specific client.]';
                    error_log('Dynamic SQL: Retrying with corrected message: ' . $corrected_message);
                    $sql_result = $groq->generate_sql($corrected_message, $schema);
                    if ($sql_result && isset($sql_result['success']) && $sql_result['success']) {
                        $sql = $sql_result['sql'];
                        $module = $sql_result['module'] ?? 'unknown';
                        error_log('Dynamic SQL: Corrected SQL: ' . $sql);
                    }
                }
            }
            
            // Validate and execute SQL
            $db_result = $this->execute_dynamic_sql($sql, $module, $message);
            
            if ($db_result === false) {
                error_log('Dynamic SQL: SQL execution failed, attempting auto-correction...');
                
                // Attempt SQL auto-correction
                $corrected_sql = $this->attempt_sql_correction($message, $sql, $schema, $module);
                if ($corrected_sql && $corrected_sql !== $sql) {
                    error_log('Dynamic SQL: Auto-corrected SQL generated, retrying...');
                    $db_result = $this->execute_dynamic_sql($corrected_sql, $module, $message);
                    if ($db_result === false) {
                        error_log('Dynamic SQL: Auto-correction also failed');
                        // Return user-friendly error message
                        return "I couldn't retrieve the data for that query. The database query failed. Please try rephrasing your question or check if the information exists in the system.";
                    }
                } else {
                    error_log('Dynamic SQL: Auto-correction not possible or not needed');
                    // Return user-friendly error message
                    return "I couldn't process that query. Please try rephrasing your question. For example, try 'How many clients do we have?' or 'Show me recent invoices.'";
                }
            }
            
            // "No data found" is a VALID response, not a failure
            if ($db_result === "No data found for this query.") {
                error_log('Dynamic SQL: No data found (valid response)');
                // Format this as a proper response
                $page_info = $this->get_page_info($module);
                $response = $this->refine_response_with_groq($message, "No records found matching your query.", 'dynamic_query', $page_info);
                return $response ?: "No records found matching your query.";
            }
            
            error_log('Dynamic SQL: Got results, formatting response...');
            
            // Get page info for the module
            $page_info = $this->get_page_info($module);
            
            // Format response with Groq (this will add links and format nicely)
            $response = $this->refine_response_with_groq($message, $db_result, 'dynamic_query', $page_info);
            
            error_log('Dynamic SQL: Response formatted successfully');
            
            // Store in cache if successful
            if ($this->cache_enabled && $response && $response !== "I couldn't process that query.") {
                $this->store_cache($message, $response, $sql, $module);
            }
            
            // Learn from successful query (async - don't block response)
            if ($this->pattern_learning_enabled && $response && $response !== "I couldn't process that query." && $db_result !== "No data found for this query.") {
                $this->learn_from_successful_query($message, $sql, $module);
            }
            
            return $response;
            
        } catch (\Exception $e) {
            log_message('error', 'Dynamic SQL generation error: ' . $e->getMessage());
            log_message('error', 'Dynamic SQL generation trace: ' . $e->getTraceAsString());
            return null;
        } catch (\Error $e) {
            log_message('error', 'Dynamic SQL generation fatal error: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Validate and execute dynamic SQL query safely
     */
    private function execute_dynamic_sql($sql, $module, $original_message = '') {
        try {
            // Security validation
            $validation_result = $this->validate_sql($sql);
            if (!$validation_result) {
                log_message('error', 'Invalid SQL query rejected: ' . $sql);
                return false;
            }
            
            // Get database connection using CodeIgniter 4 method
            $db = \Config\Database::connect();
            
            if (!$db) {
                log_message('error', 'Database connection failed');
                return false;
            }
            
            // Execute query
            try {
            $query = $db->query($sql);
            } catch (\Exception $query_e) {
                error_log('SQL query exception: ' . $query_e->getMessage());
                error_log('SQL: ' . $sql);
                $error = $db->error();
                $error_msg = isset($error['message']) ? $error['message'] : $query_e->getMessage();
                $error_code = isset($error['code']) ? $error['code'] : $query_e->getCode();
                error_log('Database error: ' . $error_msg . ' (Code: ' . $error_code . ')');
                return false;
            }
            
            if (!$query) {
                $error = $db->error();
                $error_msg = isset($error['message']) ? $error['message'] : 'Unknown error';
                $error_code = isset($error['code']) ? $error['code'] : 'N/A';
                
                // Also check query object for errors
                if (method_exists($query, 'getErrorMessage') && $query->hasError()) {
                    $error_msg = $query->getErrorMessage();
                    $error_code = $query->getErrorCode();
                }
                
                error_log('SQL execution failed: ' . $sql);
                error_log('Database error: ' . $error_msg . ' (Code: ' . $error_code . ')');
                log_message('error', 'SQL query execution failed: ' . $sql);
                log_message('error', 'Database error: ' . $error_msg . ' (Code: ' . $error_code . ')');
                return false;
            }
            
            $results = $query->getResultArray(); // Use getResultArray() for better compatibility
            
            if (empty($results)) {
                return "No data found for this query.";
            }
            
            // Format results as plain text
            $formatted_results = $this->format_sql_results($results, $module);
            
            return $formatted_results;
            
        } catch (\Exception $e) {
            $error_message = $e->getMessage();
            log_message('error', 'SQL execution error: ' . $error_message);
            log_message('error', 'SQL execution trace: ' . $e->getTraceAsString());
            log_message('error', 'SQL: ' . $sql);
            
            // Provide more specific error information
            if (stripos($error_message, 'unknown column') !== false) {
                error_log('SQL execution: Column name error detected');
            } elseif (stripos($error_message, 'unknown table') !== false) {
                error_log('SQL execution: Table name error detected');
            } elseif (stripos($error_message, 'syntax error') !== false) {
                error_log('SQL execution: Syntax error detected');
            }
            
            return false;
        } catch (\Error $e) {
            log_message('error', 'SQL execution fatal error: ' . $e->getMessage());
            log_message('error', 'SQL: ' . $sql);
            return false;
        }
    }
    
    /**
     * Attempt to auto-correct SQL query using Groq
     */
    private function attempt_sql_correction($user_message, $failed_sql, $schema, $module) {
        try {
            // Check if Groq is available
            $has_api_key = !empty($this->groq_config['groq_api_keys']) && is_array($this->groq_config['groq_api_keys']) && count($this->groq_config['groq_api_keys']) > 0;
            if (!$this->use_groq || !$has_api_key) {
                return null;
            }
            
            $groq_file = PLUGINPATH . 'crm-chatbot/libraries/Groq_api.php';
            if (!file_exists($groq_file) || !class_exists('Groq_api')) {
                return null;
            }
            
            require_once $groq_file;
            $groq = new \Groq_api($this->groq_config);            
            $schema_json = json_encode($schema, JSON_PRETTY_PRINT);
            $correction_prompt = "The following SQL query failed to execute. Please correct it based on the database schema.

Database Schema:
{$schema_json}

Failed SQL Query:
{$failed_sql}

Original User Question:
{$user_message}

Please generate a corrected SQL query that:
1. Is valid SQL syntax
2. Uses correct table and column names from the schema
3. Includes proper table prefixes if needed
4. Maintains the intent of the original query

Return JSON in this format:
{
    \"sql\": \"corrected SELECT query\",
    \"module\": \"module_name\",
    \"explanation\": \"what was corrected\"
}";
            
            $messages = array(
                array('role' => 'system', 'content' => $correction_prompt),
                array('role' => 'user', 'content' => 'Correct this SQL query.')
            );
            
            // Call make_request via Groq API (it's private, so we'll use a workaround)
            // Create a simple correction request
            $correction_result = $groq->generate_sql($user_message . " (Previous SQL failed: " . substr($failed_sql, 0, 100) . ")", $schema);
            
            if ($correction_result && isset($correction_result['success']) && $correction_result['success']) {
                error_log('SQL auto-correction: Generated corrected SQL');
                return $correction_result['sql'];
            }
            
            if ($response['success']) {
                $sql_result = $groq->parse_sql_response($response['data']);
                if ($sql_result && isset($sql_result['success']) && $sql_result['success']) {
                    error_log('SQL auto-correction: Generated corrected SQL');
                    return $sql_result['sql'];
                }
            }
            
            return null;
        } catch (\Exception $e) {
            log_message('error', 'SQL auto-correction error: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Validate SQL query for security
     */
    private function validate_sql($sql) {
        $sql_upper = strtoupper($sql);
        
        // Block dangerous operations (match whole words so "deleted" doesn't trigger "delete")
        $dangerous_keywords = array('DROP', 'DELETE', 'INSERT', 'UPDATE', 'ALTER', 'CREATE', 'TRUNCATE', 'EXEC', 'EXECUTE', 'GRANT', 'REVOKE', 'TRANSACTION', 'COMMIT', 'ROLLBACK');
        foreach ($dangerous_keywords as $keyword) {
            if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/', $sql_upper)) {
                log_message('error', 'SQL validation failed: Dangerous keyword detected: ' . $keyword);
                return false;
            }
        }
        
        // Must be SELECT only
        if (strpos($sql_upper, 'SELECT') !== 0) {
            log_message('error', 'SQL validation failed: Not a SELECT query');
            return false;
        }
        
        // Basic SQL syntax validation - check for balanced parentheses and quotes
        $open_parens = substr_count($sql, '(');
        $close_parens = substr_count($sql, ')');
        if ($open_parens !== $close_parens) {
            log_message('error', 'SQL validation failed: Unbalanced parentheses');
            return false;
        }
        
        // Validate table names against whitelist
        $schema = $this->get_database_schema();
        $allowed_tables = array();
        $table_column_map = array(); // Map tables to their valid columns
        
        foreach ($schema as $module_info) {
            $table_name = strtolower($module_info['table']);
            $allowed_tables[] = $table_name;
            $table_column_map[$table_name] = array_map('strtolower', $module_info['fields'] ?? array());
        }
        $allowed_tables[] = 'users'; // Common join table
        $allowed_tables[] = 'lead_status'; // Common join table
        $allowed_tables[] = 'lead_source'; // Common join table
        
        // Extract table names from SQL (improved regex to handle aliases and joins)
        preg_match_all('/FROM\s+(\w+)(?:\s+\w+)?/i', $sql, $from_matches);
        preg_match_all('/JOIN\s+(\w+)(?:\s+\w+)?/i', $sql, $join_matches);
        
        $all_tables = array_merge($from_matches[1] ?? array(), $join_matches[1] ?? array());
        
        if (!empty($all_tables)) {
            foreach ($all_tables as $table) {
                $table_lower = strtolower(trim($table));
                if (!in_array($table_lower, $allowed_tables)) {
                    log_message('error', 'SQL validation failed: Unauthorized table: ' . $table);
                    return false;
                }
            }
        }
        
        // Validate column names against schema (if table is identified)
        if (!empty($all_tables)) {
            $main_table = strtolower(trim($all_tables[0]));
            if (isset($table_column_map[$main_table])) {
                $allowed_columns = $table_column_map[$main_table];
                // Also allow common columns like id, deleted, created_at
                $common_columns = array('id', 'deleted', 'created_at', 'created_date', 'updated_at');
                $allowed_columns = array_merge($allowed_columns, $common_columns);
                
                // Extract column names from SELECT clause (basic extraction)
                if (preg_match('/SELECT\s+(.*?)\s+FROM/i', $sql, $select_match)) {
                    $select_clause = $select_match[1];
                    // Handle COUNT(*), SUM(), etc.
                    if (stripos($select_clause, '*') === false && stripos($select_clause, 'COUNT') === false && stripos($select_clause, 'SUM') === false) {
                        // Extract individual column names (handle aliases)
                        preg_match_all('/(\w+)(?:\s+as\s+\w+)?/i', $select_clause, $column_matches);
                        if (!empty($column_matches[1])) {
                            foreach ($column_matches[1] as $col) {
                                $col_lower = strtolower(trim($col));
                                // Skip SQL functions and keywords
                                if (!in_array($col_lower, array('distinct', 'all', 'top', 'count', 'sum', 'avg', 'max', 'min', 'as')) && 
                                    !in_array($col_lower, $allowed_columns) && 
                                    !preg_match('/^\d+$/', $col_lower)) {
                                    // Column not found - log warning but don't fail (Groq might use valid columns we don't know about)
                                    log_message('warning', 'SQL validation: Column "' . $col . '" not found in schema for table "' . $main_table . '", but allowing query');
                                }
                            }
                        }
                    }
                }
            }
        }
        
        // Must include deleted = 0 check (warning only, not failure)
        if (stripos($sql, 'deleted') === false) {
            log_message('warning', 'SQL query may be missing deleted check: ' . $sql);
        }
        
        return true;
    }
    
    /**
     * Format SQL results as plain text with clickable links
     */
    private function format_sql_results($results, $module) {
        if (empty($results)) {
            return "No data found.";
        }
        
        $schema = $this->get_database_schema();
        $module_info = $schema[$module] ?? null;
        $display_fields = $module_info['display_fields'] ?? array();
        $primary_key = $module_info['primary_key'] ?? 'id';
        $page_url_base = $module_info['page_url'] ?? $module;
        
        $formatted = array();
        $count = 0;
        $total_count = count($results);
        $is_count_query = false;
        
        // Check if this is a COUNT query (single row with count)
        if ($total_count === 1 && count($results[0]) === 1) {
            $first_key = array_key_first($results[0]);
            $first_value = reset($results[0]);
            
            // Check for boolean result (CASE WHEN queries return 0 or 1)
            if (isset($results[0]['result']) && ($first_value == 0 || $first_value == 1)) {
                return "result: " . ($first_value == 1 ? "1" : "0");
            }
            
            if (stripos($first_key, 'count') !== false || stripos($first_key, 'total') !== false) {
                $is_count_query = true;
                $count_value = $first_value;
                return "Found {$count_value} result" . ($count_value != 1 ? 's' : '') . ".";
            }
        }
        
        foreach ($results as $row) {
            $count++;
            if ($count > 100) break; // Limit to 100 results for dynamic queries
            
            $row_id = null;
            $row_title = null;
            $row_data = array();
            
            // Find ID and title/name field for link generation
            foreach ($row as $key => $value) {
                if ($value === null) {
                    continue;
                }
                
                // Identify primary key
                if ($key === $primary_key || $key === 'id' || stripos($key, '_id') !== false && $key === $primary_key) {
                    $row_id = $value;
                }
                
                // Identify title/name field for display
                if ($row_title === null && (
                    stripos($key, 'title') !== false || 
                    stripos($key, 'name') !== false || 
                    stripos($key, 'company_name') !== false ||
                    stripos($key, 'display_id') !== false
                )) {
                    $row_title = $value;
                }
            }
            
            // Format each field
            foreach ($row as $key => $value) {
                // Skip null values and ID fields (we'll use them for links)
                if ($value === null || $key === $primary_key || $key === 'id') {
                    continue;
                }
                
                // Format based on field type
                if (stripos($key, 'date') !== false && $value && $value !== '0000-00-00' && $value !== '0000-00-00 00:00:00') {
                    try {
                        $value = date('d M, Y', strtotime($value));
                    } catch (Exception $e) {
                        // Keep original value if date parsing fails
                    }
                } elseif (stripos($key, 'time') !== false && $value && $value !== '00:00:00') {
                    try {
                        $value = date('h:i A', strtotime($value));
                    } catch (Exception $e) {
                        // Keep original value
                    }
                } elseif ((stripos($key, 'amount') !== false || stripos($key, 'value') !== false || stripos($key, 'price') !== false || stripos($key, 'total') !== false) && is_numeric($value)) {
                    if (function_exists('to_currency')) {
                        $value = to_currency($value);
                    } else {
                        $value = number_format($value, 2);
                    }
                }
                
                // Only include non-empty values
                if ($value !== '' && $value !== null) {
                    $row_data[] = $value;
                }
            }
            
            if (!empty($row_data)) {
                $display_text = $row_title ? $row_title : implode(' - ', array_slice($row_data, 0, 3));
                
                // Generate clickable link if we have an ID
                if ($row_id && is_numeric($row_id)) {
                    try {
                        $item_url = $this->get_page_url($page_url_base, array('view_id' => $row_id));
                        $formatted[] = $count . ". " . $display_text . "\n" . $item_url;
                    } catch (\Exception $e) {
                        // If URL generation fails, just show text
                        $formatted[] = $count . ". " . $display_text;
                    }
                } else {
                    // No ID, just show formatted data
                    $formatted[] = $count . ". " . implode(' - ', $row_data);
                }
            }
        }
        
        if (empty($formatted)) {
            return "No data found.";
        }
        
        $result_text = implode("\n\n", $formatted);
        
        if ($total_count > 100) {
            return "Found {$total_count} result" . ($total_count != 1 ? 's' : '') . " (showing first 100):\n\n" . $result_text;
        }
        
        return "Found {$total_count} result" . ($total_count != 1 ? 's' : '') . ":\n\n" . $result_text;
    }
    
    /**
     * Get database schema for all modules (for dynamic SQL generation)
     */
    private function get_database_schema() {
        return array(
            'invoices' => array(
                'table' => 'invoices',
                'primary_key' => 'id',
                'fields' => array('id', 'display_id', 'invoice_date', 'invoice_value', 'status', 'client_id', 'created_at', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'invoices',
                'display_fields' => array('display_id', 'invoice_value', 'invoice_date'),
                'filter_fields' => array('status', 'invoice_date', 'invoice_value')
            ),
            'clients' => array(
                'table' => 'clients',
                'primary_key' => 'id',
                'fields' => array('id', 'company_name', 'email', 'phone', 'created_date', 'is_lead', 'lead_status_id', 'lead_source_id', 'owner_id', 'deleted', 'type', 'address', 'city', 'state', 'country', 'website', 'vat_number', 'gst_number'),
                'relations' => array(
                    'lead_status' => array('table' => 'lead_status', 'field' => 'id', 'join_field' => 'lead_status_id'),
                    'lead_source' => array('table' => 'lead_source', 'field' => 'id', 'join_field' => 'lead_source_id')
                ),
                'page_url' => 'clients',
                'display_fields' => array('company_name', 'email', 'phone', 'created_date'),
                'filter_fields' => array('is_lead', 'created_date', 'lead_status_id', 'lead_source_id', 'owner_id', 'type'),
                'notes' => 'For status queries: Use lead_status_id to join with lead_status table. For inactive clients, check if is_lead = 0 and deleted = 0. For active clients, check if deleted = 0.'
            ),
            'leads' => array(
                'table' => 'clients',
                'primary_key' => 'id',
                'fields' => array('id', 'company_name', 'email', 'phone', 'created_date', 'is_lead', 'lead_status_id', 'lead_source_id', 'deleted'),
                'relations' => array(
                    'lead_status' => array('table' => 'lead_status', 'field' => 'id', 'join_field' => 'lead_status_id'),
                    'lead_source' => array('table' => 'lead_source', 'field' => 'id', 'join_field' => 'lead_source_id')
                ),
                'page_url' => 'leads',
                'display_fields' => array('company_name', 'email', 'phone'),
                'filter_fields' => array('is_lead', 'lead_status_id', 'lead_source_id', 'created_date'),
                'where_condition' => 'is_lead = 1',
                'status_values' => array(
                    'lead_status' => array(
                        'table' => 'lead_status',
                        'key_field' => 'key_name',
                        'title_field' => 'title',
                        'common_values' => array('new', 'contacted', 'qualified', 'discussion', 'negotiation', 'won', 'lost')
                    )
                ),
                'notes' => 'For lead status queries: Join with lead_status table using lead_status_id. Match status by title field (case-insensitive LIKE match). Note: lead_status table has columns: id, title, color, sort, deleted (NO key_name column). Always use: lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE \'%status_value%\' LIMIT 1)'
            ),
            'projects' => array(
                'table' => 'projects',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'start_date', 'deadline', 'status_id', 'client_id', 'created_at', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'projects',
                'display_fields' => array('title', 'start_date', 'deadline'),
                'filter_fields' => array('status_id', 'start_date', 'deadline')
            ),
            'tasks' => array(
                'table' => 'tasks',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'due_date', 'status_id', 'assigned_to', 'created_at', 'deleted'),
                'relations' => array(),
                'page_url' => 'tasks',
                'display_fields' => array('title', 'due_date', 'status_id'),
                'filter_fields' => array('status_id', 'due_date', 'assigned_to')
            ),
            'events' => array(
                'table' => 'events',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'start_date', 'end_date', 'start_time', 'client_id', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'events',
                'display_fields' => array('title', 'start_date', 'start_time'),
                'filter_fields' => array('start_date', 'end_date', 'client_id')
            ),
            'expenses' => array(
                'table' => 'expenses',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'amount', 'expense_date', 'category_id', 'project_id', 'deleted'),
                'relations' => array(
                    'expense_categories' => array('table' => 'expense_categories', 'field' => 'id', 'join_field' => 'category_id'),
                    'projects' => array('table' => 'projects', 'field' => 'id', 'join_field' => 'project_id')
                ),
                'page_url' => 'expenses',
                'display_fields' => array('title', 'amount', 'expense_date'),
                'filter_fields' => array('expense_date', 'category_id', 'amount')
            ),
            'notes' => array(
                'table' => 'notes',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'description', 'created_at', 'created_by', 'deleted'),
                'relations' => array(),
                'page_url' => 'notes',
                'display_fields' => array('title', 'created_at'),
                'filter_fields' => array('created_at', 'created_by')
            ),
            'tickets' => array(
                'table' => 'tickets',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'status', 'ticket_type_id', 'client_id', 'created_at', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'tickets',
                'display_fields' => array('title', 'status', 'created_at'),
                'filter_fields' => array('status', 'ticket_type_id', 'created_at')
            ),
            'estimates' => array(
                'table' => 'estimates',
                'primary_key' => 'id',
                'fields' => array('id', 'display_id', 'estimate_date', 'status', 'client_id', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'estimates',
                'display_fields' => array('display_id', 'estimate_date', 'status'),
                'filter_fields' => array('status', 'estimate_date')
            ),
            'proposals' => array(
                'table' => 'proposals',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'proposal_date', 'status', 'client_id', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'proposals',
                'display_fields' => array('title', 'proposal_date', 'status'),
                'filter_fields' => array('status', 'proposal_date')
            ),
            'contracts' => array(
                'table' => 'contracts',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'start_date', 'end_date', 'client_id', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'contracts',
                'display_fields' => array('title', 'start_date', 'end_date'),
                'filter_fields' => array('start_date', 'end_date')
            ),
            'orders' => array(
                'table' => 'orders',
                'primary_key' => 'id',
                'fields' => array('id', 'order_id', 'order_date', 'status_id', 'client_id', 'deleted'),
                'relations' => array(
                    'clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id'),
                    'order_status' => array('table' => 'order_status', 'field' => 'id', 'join_field' => 'status_id')
                ),
                'page_url' => 'orders',
                'display_fields' => array('order_id', 'order_date', 'status_id'),
                'filter_fields' => array('status_id', 'order_date')
            ),
            'subscriptions' => array(
                'table' => 'subscriptions',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'status', 'client_id', 'created_at', 'deleted'),
                'relations' => array('clients' => array('table' => 'clients', 'field' => 'id', 'join_field' => 'client_id')),
                'page_url' => 'subscriptions',
                'display_fields' => array('title', 'status', 'created_at'),
                'filter_fields' => array('status', 'created_at')
            ),
            'attendance' => array(
                'table' => 'attendance',
                'primary_key' => 'id',
                'fields' => array('id', 'user_id', 'in_time', 'out_time', 'status', 'deleted'),
                'relations' => array('users' => array('table' => 'users', 'field' => 'id', 'join_field' => 'user_id')),
                'page_url' => 'attendance',
                'display_fields' => array('in_time', 'out_time', 'status'),
                'filter_fields' => array('in_time', 'status')
            ),
            'leaves' => array(
                'table' => 'leave_applications',
                'primary_key' => 'id',
                'fields' => array('id', 'applicant_id', 'start_date', 'end_date', 'status', 'leave_type_id', 'deleted'),
                'relations' => array('users' => array('table' => 'users', 'field' => 'id', 'join_field' => 'applicant_id')),
                'page_url' => 'leaves',
                'display_fields' => array('start_date', 'end_date', 'status'),
                'filter_fields' => array('status', 'start_date', 'end_date')
            ),
            'timesheets' => array(
                'table' => 'project_time',
                'primary_key' => 'id',
                'fields' => array('id', 'user_id', 'project_id', 'task_id', 'start_time', 'end_time', 'hours', 'deleted'),
                'relations' => array(
                    'users' => array('table' => 'users', 'field' => 'id', 'join_field' => 'user_id'),
                    'projects' => array('table' => 'projects', 'field' => 'id', 'join_field' => 'project_id')
                ),
                'page_url' => 'timesheets',
                'display_fields' => array('start_time', 'end_time', 'hours'),
                'filter_fields' => array('start_time', 'project_id')
            ),
            'announcements' => array(
                'table' => 'announcements',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'start_date', 'end_date', 'created_at', 'deleted'),
                'relations' => array(),
                'page_url' => 'announcements',
                'display_fields' => array('title', 'start_date', 'end_date'),
                'filter_fields' => array('start_date', 'end_date')
            ),
            'todo' => array(
                'table' => 'to_do',
                'primary_key' => 'id',
                'fields' => array('id', 'title', 'status', 'start_date', 'created_by', 'deleted'),
                'relations' => array(),
                'page_url' => 'todo',
                'display_fields' => array('title', 'status', 'start_date'),
                'filter_fields' => array('status', 'start_date')
            ),
            'files' => array(
                'table' => 'general_files',
                'primary_key' => 'id',
                'fields' => array('id', 'file_name', 'created_at', 'uploaded_by', 'deleted'),
                'relations' => array(),
                'page_url' => 'file_manager',
                'display_fields' => array('file_name', 'created_at'),
                'filter_fields' => array('created_at')
            )
        );
    }
    
    /**
     * Refine response with Groq API (includes page links)
     */
    private function refine_response_with_groq($user_question, $db_result, $intent, $page_info = null) {
        try {
            $groq_file = PLUGINPATH . 'crm-chatbot/libraries/Groq_api.php';
            if (!file_exists($groq_file)) {
                return $db_result; // Fallback to raw result
            }
            
            require_once $groq_file;
            
            if (!class_exists('Groq_api')) {
                return $db_result; // Fallback to raw result
            }
            
            $groq = new \Groq_api($this->groq_config);
            $refined = $groq->refine_response($user_question, $db_result, $intent, $page_info);
            
            // Ensure refined response is a string
            if (!is_string($refined) || empty(trim($refined))) {
                error_log('refine_response_with_groq: Groq returned invalid response, using db_result fallback');
                return $db_result; // Return original formatted result
            }
            
            return $refined;
        } catch (Exception $e) {
            log_message('error', 'Groq refinement error: ' . $e->getMessage());
            return $db_result; // Fallback to raw result
        } catch (Error $e) {
            log_message('error', 'Groq refinement fatal error: ' . $e->getMessage());
            return $db_result; // Fallback to raw result
        }
    }

    /**
     * Get page info for an intent
     */
    private function get_page_info_for_intent($intent) {
        $intent_module_map = array(
            'invoice_count' => 'invoices',
            'invoice_total' => 'invoices',
            'invoice_list' => 'invoices',
            'client_count' => 'clients',
            'client_list' => 'clients',
            'project_count' => 'projects',
            'project_list' => 'projects',
            'task_info' => 'tasks',
            'task_list' => 'tasks',
            'task_list_by_client' => 'tasks',
            'task_list_by_status' => 'tasks',
            'task_list_by_assigned' => 'tasks',
            'task_list_by_related' => 'tasks',
            'invoice_list_by_client' => 'invoices',
            'invoice_total_by_client' => 'invoices',
            'invoice_list_by_deadline' => 'invoices',
            'invoice_list_by_status_count' => 'invoices',
            'invoice_total_by_status' => 'invoices',
            'estimate_list_by_client' => 'estimates',
            'proposal_list_by_client' => 'proposals',
            'order_list_by_client' => 'orders',
            'lead_list_by_status' => 'leads',
            'lead_list_by_source' => 'leads',
            'lead_count_by_source' => 'leads',
            'project_list_by_type' => 'projects',
            'project_list_by_status' => 'projects',
            'project_list_by_assigned' => 'projects',
            'project_list_by_deadline' => 'projects',
            'client_list_by_assigned' => 'clients',
            'lead_count' => 'leads',
            'lead_list' => 'leads',
            'event_list' => 'events',
            'expense_total' => 'expenses',
            'expense_list' => 'expenses',
            'note_count' => 'notes',
            'note_list' => 'notes',
            'message_count' => 'messages',
            'ticket_count' => 'tickets',
            'ticket_list' => 'tickets',
            'estimate_count' => 'estimates',
            'estimate_list' => 'estimates',
            'proposal_count' => 'proposals',
            'proposal_list' => 'proposals',
            'contract_count' => 'contracts',
            'contract_list' => 'contracts',
            'order_count' => 'orders',
            'order_list' => 'orders',
            'subscription_count' => 'subscriptions',
            'subscription_list' => 'subscriptions',
            'attendance_list' => 'attendance',
            'leave_count' => 'leaves',
            'leave_list' => 'leaves',
            'timesheet_hours' => 'timesheets',
            'announcement_list' => 'announcements',
            'todo_list' => 'todo',
            'file_count' => 'files',
        );
        
        $module = $intent_module_map[$intent] ?? 'dashboard';
        return $this->get_page_info($module);
    }
    
    /**
     * Execute intent based on parsed result
     * @param bool $return_raw If true, returns array with 'data' and 'page_info'. If false, returns formatted string.
     */
    private function execute_intent($intent, $parameters, $return_raw = false) {
        $page_info = $this->get_page_info_for_intent($intent);
        $data = null;
        
        switch ($intent) {
            case 'invoice_count':
                $data = $this->get_invoice_count_from_params($parameters, $return_raw);
                break;
                
            case 'invoice_total':
                $data = $this->get_invoice_total_from_params($parameters, $return_raw);
                break;
                
            case 'invoice_list':
                $data = $this->get_invoice_list_from_params($parameters, $return_raw);
                break;
                
            case 'client_count':
                $data = $this->get_client_count($return_raw);
                break;
                
            case 'client_list':
                $data = $this->get_client_list($return_raw);
                break;
                
            case 'project_count':
                $data = $this->get_project_count_from_params($parameters, $return_raw);
                break;
                
            case 'project_list':
                $data = $this->get_project_list_from_params($parameters, $return_raw);
                break;
                
            case 'task_info':
                $data = $this->get_task_info_from_params($parameters, $return_raw);
                break;
                
            case 'task_list':
                $data = $this->get_task_list_from_params($parameters, $return_raw);
                break;
                
            case 'task_list_by_client':
                $data = $this->get_task_list_by_client($parameters, $return_raw);
                break;
                
            case 'task_list_by_status':
                $data = $this->get_task_list_by_status($parameters, $return_raw);
                break;
                
            case 'task_list_by_assigned':
                $data = $this->get_task_list_by_assigned($parameters, $return_raw);
                break;
                
            case 'task_list_by_related':
                $data = $this->get_task_list_by_related($parameters, $return_raw);
                break;
                
            case 'invoice_list_by_client':
                $data = $this->get_invoice_list_by_client($parameters, $return_raw);
                break;
                
            case 'invoice_total_by_client':
                $data = $this->get_invoice_total_by_client($parameters, $return_raw);
                break;
                
            case 'invoice_list_by_deadline':
                $data = $this->get_invoice_list_by_deadline($parameters, $return_raw);
                break;
                
            case 'invoice_list_by_status_count':
                $data = $this->get_invoice_list_by_status_count($parameters, $return_raw);
                break;
                
            case 'invoice_total_by_status':
                $data = $this->get_invoice_total_by_status($parameters, $return_raw);
                break;
                
            case 'lead_list_by_status':
                $data = $this->get_lead_list_by_status($parameters, $return_raw);
                break;
                
            case 'lead_list_by_source':
                $data = $this->get_lead_list_by_source($parameters, $return_raw);
                break;
                
            case 'lead_count_by_source':
                $data = $this->get_lead_count_by_source($parameters, $return_raw);
                break;
                
            case 'project_list_by_type':
                $data = $this->get_project_list_by_type($parameters, $return_raw);
                break;
                
            case 'project_list_by_status':
                $data = $this->get_project_list_by_status($parameters, $return_raw);
                break;
                
            case 'project_list_by_assigned':
                $data = $this->get_project_list_by_assigned($parameters, $return_raw);
                break;
                
            case 'project_list_by_deadline':
                $data = $this->get_project_list_by_deadline($parameters, $return_raw);
                break;
                
            case 'client_list_by_assigned':
                $data = $this->get_client_list_by_assigned($parameters, $return_raw);
                break;
                
            // Phase 1: New modules
            case 'lead_count':
                $data = $this->get_lead_count_from_params($parameters, $return_raw);
                break;
                
            case 'lead_list':
                $data = $this->get_lead_list($return_raw);
                break;
                
            case 'event_list':
                $data = $this->get_event_list_from_params($parameters, $return_raw);
                break;
                
            case 'expense_total':
                $data = $this->get_expense_total_from_params($parameters, $return_raw);
                break;
                
            case 'expense_list':
                $data = $this->get_expense_list_from_params($parameters, $return_raw);
                break;
                
            case 'note_count':
                $data = $this->get_note_count($return_raw);
                break;
                
            case 'note_list':
                $data = $this->get_note_list($return_raw);
                break;
                
            case 'message_count':
                $data = $this->get_message_count($return_raw);
                break;
                
            case 'ticket_count':
                $data = $this->get_ticket_count_from_params($parameters, $return_raw);
                break;
                
            case 'ticket_list':
                $data = $this->get_ticket_list_from_params($parameters, $return_raw);
                break;
                
            // Phase 2: Sales modules
            case 'estimate_count':
                $data = $this->get_estimate_count_from_params($parameters, $return_raw);
                break;
                
            case 'estimate_list':
                $data = $this->get_estimate_list_from_params($parameters, $return_raw);
                break;
                
            case 'proposal_count':
                $data = $this->get_proposal_count_from_params($parameters, $return_raw);
                break;
                
            case 'proposal_list':
                $data = $this->get_proposal_list_from_params($parameters, $return_raw);
                break;
                
            case 'contract_count':
                $data = $this->get_contract_count($return_raw);
                break;
                
            case 'contract_list':
                $data = $this->get_contract_list($return_raw);
                break;
                
            case 'order_count':
                $data = $this->get_order_count_from_params($parameters, $return_raw);
                break;
                
            case 'order_list':
                $data = $this->get_order_list_from_params($parameters, $return_raw);
                break;
                
            case 'subscription_count':
                $data = $this->get_subscription_count_from_params($parameters, $return_raw);
                break;
                
            case 'subscription_list':
                $data = $this->get_subscription_list($return_raw);
                break;
                
            // Phase 3: Team modules
            case 'attendance_list':
                $data = $this->get_attendance_list_from_params($parameters, $return_raw);
                break;
                
            case 'leave_count':
                $data = $this->get_leave_count_from_params($parameters, $return_raw);
                break;
                
            case 'leave_list':
                $data = $this->get_leave_list_from_params($parameters, $return_raw);
                break;
                
            case 'timesheet_hours':
                $data = $this->get_timesheet_hours_from_params($parameters, $return_raw);
                break;
                
            // Phase 4: Other modules
            case 'announcement_list':
                $data = $this->get_announcement_list($return_raw);
                break;
                
            case 'todo_list':
                $data = $this->get_todo_list_from_params($parameters, $return_raw);
                break;
                
            case 'file_count':
                $data = $this->get_file_count($return_raw);
                break;
                
            default:
                $data = $return_raw ? "No data found" : "I'm not sure how to help with that. Try asking about invoices, clients, projects, tasks, leads, events, expenses, notes, messages, tickets, estimates, proposals, contracts, orders, subscriptions, attendance, leaves, timesheets, announcements, todo, or files.";
        }
        
        if ($return_raw) {
            return array(
                'data' => $data,
                'page_info' => $page_info
            );
        }
        
        return $data;
    }

    /**
     * Parse and respond using regex patterns (fallback)
     */
    private function parse_and_respond($message) {
        $message_lower = strtolower(trim($message));
        
        // Handle greetings first
        if (preg_match('/^(hi|hello|hey|greetings|good morning|good afternoon|good evening)$/i', $message_lower)) {
            return "Hello! I'm your CRM assistant. I can help you with information about invoices, clients, projects, tasks, leads, and more. What would you like to know?";
        }
        
        // CRITICAL: Handle invoice total queries BEFORE project price queries to avoid conflicts
        // Match: "Total of invoices amount of Easy Padhai", "total invoice amount for client X"
        if (preg_match('/\b(total|amount|sum)\s+(?:of\s+)?(?:invoices?|invoice\s+amount)\s+(?:of|for)\s+[“"\'‘’]?([^"“”\'‘’]+?)(?:(?:\s+(?:invoices?|amount|total))?[”"\'‘’]?|\?|$)/i', $message, $matches) ||
            preg_match('/\b(total|amount)\s+of\s+[“"\'‘’]?([^"“”\'‘’]+?)(?:(?:\s+(?:invoices?|amount|total))?[”"\'‘’]?|\?|$)\s+(?:invoices?|invoice\s+amount)/i', $message, $matches)) {
            $client_name = trim($matches[2] ?? '');
            if (!empty($client_name)) {
                // Clean up client name
                $client_name = preg_replace('/\b(client|Client|total|amount|money|paid|invoices?|invocies?|all|sum|value)\b/i', '', $client_name);
                $client_name = preg_replace('/^(?:invoices?\s+)?amount\s+of\s+/i', '', $client_name);
                $client_name = preg_replace('/^(?:sum\s+of\s+)/i', '', $client_name);
                $client_name = preg_replace('/^(?:of|for|the)\s+/i', '', $client_name);
                $client_name = $this->normalize_client_name_input($client_name);
                
                if (!empty($client_name)) {
                    try {
                        error_log('Regex matched invoice total query (before project price): ' . $message . ', client: ' . $client_name);
                        return $this->get_invoice_total_by_client(array('client_name' => $client_name), false);
                    } catch (\Exception $e) {
                        error_log('Error in get_invoice_total_by_client (before project price): ' . $e->getMessage());
                    } catch (\Error $e) {
                        error_log('Fatal error in get_invoice_total_by_client (before project price): ' . $e->getMessage());
                    }
                }
            }
        }
        
        // Handle project price queries (IMPROVED: Better pattern matching)
        // BUT ONLY if NOT an invoice total query (check for "invoice" keyword)
        if (!preg_match('/\binvoice/i', $message) && 
            (preg_match('/\b(what is|what\'s|tell me|show me|give me)\s+(?:the\s+)?(?:price|cost|budget|amount|value|quoted amount|estimated price|assigned amount)\s+(?:of|for)\s+(?:the\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)*(?:\s+(?:Re-?Design|Re-?Development|project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app))?)/i', $message, $matches) ||
            preg_match('/\b(price|cost|budget|amount|value)\s+(?:of|for)\s+(?:the\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)*(?:\s+(?:Re-?Design|Re-?Development|project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app))?)/i', $message, $matches))) {
            $project_name = trim($matches[2] ?? $matches[1] ?? '');
            if (!empty($project_name)) {
                try {
                    error_log('Regex matched project price query: ' . $message . ', project: ' . $project_name);
                    return $this->get_project_price($project_name, false);
                } catch (\Exception $e) {
                    error_log('Error in get_project_price: ' . $e->getMessage());
                }
            }
        }
        
        // Handle project price comparison queries (IMPROVED)
        if (preg_match('/\b(what is|what\'s|tell me|show me)\s+(?:the\s+)?(?:price|cost|budget)\s+difference\s+between\s+(?:project\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)\s+and\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)/i', $message, $matches)) {
            $project1_name = trim($matches[2]);
            $project2_name = trim($matches[3]);
            if (!empty($project1_name) && !empty($project2_name)) {
                try {
                    error_log('Regex matched project price difference query: ' . $message);
                    return $this->get_project_price_difference($project1_name, $project2_name, false);
                } catch (\Exception $e) {
                    error_log('Error in get_project_price_difference: ' . $e->getMessage());
                }
            }
        }
        
        // Catch simple single-word queries first
        if (preg_match('/^(client|clients)$/i', $message_lower)) {
            try {
                return $this->get_client_list();
            } catch (\Exception $e) {
                error_log('Error in get_client_list (simple): ' . $e->getMessage());
            }
        }
        
        if (preg_match('/^(lead|leads)$/i', $message_lower)) {
            try {
                return $this->get_lead_list();
            } catch (\Exception $e) {
                error_log('Error in get_lead_list (simple): ' . $e->getMessage());
            }
        }
        
        if (preg_match('/^(task|tasks)$/i', $message_lower)) {
            try {
                return $this->get_task_list('my_tasks');
            } catch (\Exception $e) {
                error_log('Error in get_task_list (simple): ' . $e->getMessage());
            }
        }
        
        // Invoice count queries - improved to catch variations
        // Match: "how many invoices", "how many invoices in this month", "invoice count", etc.
        if (preg_match('/\b(how many|count|total|number of).*\binvoice/i', $message) || 
            preg_match('/\binvoice.*\b(count|total|how many|number)/i', $message) ||
            preg_match('/\bhow many.*\binvoice/i', $message)) {
            $amount_keywords_present = preg_match('/\b(amount|value|sum|money|paid|invoiced|billed|revenue)\b/i', $message);
            if ($amount_keywords_present) {
                error_log('Regex: Invoice count pattern found but amount keywords present, letting amount handlers run');
                // Skip count handling so that invoice total blocks can process it
            } else {
            // Check if this is a client-specific query (has client name in quotes or after "for")
            $is_client_specific = preg_match('/["\']([^"\']+)["\']/', $message) || 
                                  preg_match('/\b(?:invoices?)\s+(?:for|of)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $message) ||
                                  preg_match('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\s+(?:has|client)\s+(?:invoices?)/i', $message);
            
            if ($is_client_specific) {
                // FIXED: Actually handle client-specific invoice queries instead of skipping
                error_log('Regex: Detected client-specific invoice query, handling it...');
                $client_name = null;
                
                // Extract client name
                if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                    $client_name = trim($matches[1]);
                } elseif (preg_match('/\b(?:invoices?)\s+(?:for|of)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $message, $matches)) {
                    $client_name = trim($matches[1]);
                } elseif (preg_match('/\b(?:for|of)\s+["\']?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)["\']?/i', $message, $matches)) {
                    $client_name = trim($matches[1]);
                }
                
                $client_name = $this->normalize_client_name_input($client_name);
                
                if (!empty($client_name)) {
                    try {
                        $db = \Config\Database::connect();
                        $client_row = $this->find_client_row_by_name($db, $client_name);
                        if ($client_row) {
                            $client_id = $client_row->id;
                            $actual_client_name = $client_row->company_name;
                            
                            $invoices_table = $db->prefixTable('invoices');
                            $sql = "SELECT COUNT(*) as count FROM $invoices_table WHERE deleted = 0 AND client_id = $client_id";
                            $result = $db->query($sql)->getRow();
                            $count = $result->count ?? 0;
                            
                            error_log('Regex: Client-specific invoice count: ' . $count . ' for client: ' . $actual_client_name);
                            return "You have generated {$count} invoice" . ($count != 1 ? 's' : '') . " for {$actual_client_name}.";
                        } else {
                            error_log('Regex: Client not found: ' . $client_name);
                            return "I couldn't find a client named '{$client_name}'. Please check the spelling and try again.";
                        }
                    } catch (\Exception $e) {
                        error_log('Error in client-specific invoice count: ' . $e->getMessage());
                        error_log('Error trace: ' . $e->getTraceAsString());
                    } catch (\Error $e) {
                        error_log('Fatal error in client-specific invoice count: ' . $e->getMessage());
                    }
                }
                return "";
            } else {
                try {
                    error_log('Regex matched invoice count query: ' . $message);
                    $period = 'all';
                    if (preg_match('/this month/i', $message)) {
                        $period = 'this_month';
                    } elseif (preg_match('/this year/i', $message)) {
                        $period = 'this_year';
                    } elseif (preg_match('/last month/i', $message)) {
                        $period = 'last_month';
                    }
                    error_log('Invoice count period: ' . $period);
                    $result = $this->get_invoice_count($period);
                    error_log('Invoice count result: ' . substr($result, 0, 100));
                    return $result;
                } catch (\Exception $e) {
                    error_log('Error in invoice count regex handler: ' . $e->getMessage());
                    error_log('Error trace: ' . $e->getTraceAsString());
                    return "I encountered an error. Please try again.";
                } catch (\Error $e) {
                    error_log('Fatal error in invoice count regex handler: ' . $e->getMessage());
                    return "I encountered a fatal error. Please try again.";
                }
                }
            }
        }
        
        // Invoice total queries - improved to catch variations
        // Match: "sum of all invoice amounts", "total invoice amount", "invoice total", "sum of invoices"
        // IMPROVED: Also match "sum of all invoice amounts this year"
        if (preg_match('/\b(invoice.*total|total.*invoice|invoice.*sum|sum.*invoice|sum of all invoice|total invoice amount)/i', $message)) {
            $period = 'all';
            if (preg_match('/this month/i', $message)) {
                $period = 'this_month';
            } elseif (preg_match('/this year/i', $message)) {
                $period = 'this_year';
            } elseif (preg_match('/last month/i', $message)) {
                $period = 'last_month';
            }
            
            try {
                error_log('Regex matched invoice total query: ' . $message . ', period: ' . $period);
                // Check if user mentioned a specific client
                $client_name = null;
                if (preg_match('/\b(?:for|of)\s+(?:the\s+)?(?:client\s+)?[“"\'‘’]?([^"“”\'‘’]+?)[”"\'‘’]?(?:\?|$)/i', $message, $client_matches)) {
                    $client_name = $this->normalize_client_name_input($client_matches[1]);
                } elseif (preg_match('/["“”\'‘’]([^"“”\'‘’]+)["“”\'‘’]/i', $message, $client_matches)) {
                    $client_name = $this->normalize_client_name_input($client_matches[1]);
                }
                
                if (!empty($client_name)) {
                    $client_name = preg_replace('/\b(client|Client|total|amount|money|paid|invoices?|invocies?|all|sum|value)\b/i', '', $client_name);
                    $client_name = preg_replace('/^(?:invoices?\s+)?amount\s+of\s+/i', '', $client_name);
                    $client_name = preg_replace('/^(?:sum\s+of\s+)/i', '', $client_name);
                    $client_name = preg_replace('/^(?:of|for|the)\s+/i', '', $client_name);
                    $client_name = $this->normalize_client_name_input($client_name);
                }
                
                if (!empty($client_name)) {
                    error_log('Regex: Invoice total query detected client hint: ' . $client_name);
                    try {
                        return $this->get_invoice_total_by_client(array('client_name' => $client_name), false);
                    } catch (\Exception $e) {
                        error_log('Error getting invoice total by client (generic block): ' . $e->getMessage());
                    }
                }
                
                return $this->get_invoice_total($period);
            } catch (\Exception $e) {
                error_log('Error in get_invoice_total: ' . $e->getMessage());
            } catch (\Error $e) {
                error_log('Fatal error in get_invoice_total: ' . $e->getMessage());
            }
        }
        
        // Invoice list queries - improved to catch variations
        if (preg_match('/\binvoice/i', $message) && !preg_match('/\b(how many|total|count|number of)/i', $message)) {
            $trimmed = trim(strtolower($message));
            // Match variations: "invoices", "show me invoices", "I need invoices", "give me invoices", etc.
            if (preg_match('/^(invoice|invoices)$/i', $trimmed) ||
                preg_match('/\b(show|list|display|get|fetch|give|need|want|see|tell|can you|please).*\binvoice/i', $message) ||
                preg_match('/\binvoice.*\b(name|list|show|display|all|whole|entire|recent|top|latest|last)/i', $message) ||
                preg_match('/\b(name|title).*\binvoice/i', $message)) {
                
                // Extract number if asking for "recent 3 invoices", "top 5 invoices", etc.
                $limit = null;
                if (preg_match('/\b(recent|top|latest|last)\s+(\d+)\s+invoice/i', $message, $matches)) {
                    $limit = intval($matches[2]);
                } elseif (preg_match('/\b(recent|top|latest|last)\s+invoice/i', $message)) {
                    $limit = 1; // "recent invoice" = 1 invoice
                }
                
                // Extract status
                $status = 'all';
                if (preg_match('/\b(paid|fully paid)\b/i', $message)) {
                    $status = 'paid';
                } elseif (preg_match('/\b(unpaid|not paid)\b/i', $message)) {
                    $status = 'unpaid';
                } elseif (preg_match('/\boverdue\b/i', $message)) {
                    $status = 'overdue';
                } elseif (preg_match('/\bdraft\b/i', $message)) {
                    $status = 'draft';
                } elseif (preg_match('/\b(cancelled|failed)\b/i', $message)) {
                    $status = 'cancelled';
                }
                
                // Extract period
                $period = 'all';
                if (preg_match('/this month/i', $message)) {
                    $period = 'this_month';
                } elseif (preg_match('/this year/i', $message)) {
                    $period = 'this_year';
                } elseif (preg_match('/last month/i', $message)) {
                    $period = 'last_month';
                }
                
                return $this->get_invoice_list($period, $status, false, $limit);
            }
        }
        
        // IMPORTANT: Check COUNT queries BEFORE list queries to avoid conflicts
        
        // CRITICAL: Project/Invoice/Task count queries MUST come BEFORE client count
        // to avoid matching "how many projects for 'client' client?" as client count
        
        // Project count - improved pattern matching
        // CRITICAL: Check for client-specific queries FIRST before generic project count
        if (preg_match('/\b(how many|total|count|number of).*project|\bproject.*\b(count|total|how many|number)/i', $message)) {
            $handled_status_query = false;
            $status = null;
            $has_status_phrase = preg_match('/\b(?:status|on)\s+["\']?(hold|open|closed|active|inactive|completed|canceled|cancelled)["\']?/i', $message)
                || preg_match('/\b(hold|open|closed|completed|canceled|cancelled|active|inactive)\b/i', $message);
            if ($has_status_phrase) {
                error_log('Regex: Detected status-based project query, handling before client extraction...');
                $status = $this->extract_status($message);
                if (!empty($status)) {
                    try {
                        $result = $this->get_project_count($status);
                        if ($result && !empty(trim($result))) {
                            return $result;
                        } else {
                            $handled_status_query = true; // don't treat status word as client name
                        }
                    } catch (\Exception $e) {
                        error_log('Error in status-based project count: ' . $e->getMessage());
                        error_log('Error trace: ' . $e->getTraceAsString());
                    } catch (\Error $e) {
                        error_log('Fatal error in status-based project count: ' . $e->getMessage());
                    }
                } else {
                    $handled_status_query = true;
                }
                // fall through to pattern matching if status extraction failed
            }
            
            // Check if this is a client-specific query (has client name in quotes, "for client", or "has")
            // Also check for "for 'client' client" pattern
            if (!$handled_status_query) {
            $is_client_specific = preg_match('/["\']([^"\']+)["\']/', $message) || 
                                  preg_match('/\b(?:projects?)\s+(?:for|of|we have)\s+["\']?([^"\']+)["\']?/i', $message) ||
                                  preg_match('/\b(?:projects?)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\s+has/i', $message) ||
                                  preg_match('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\s+(?:has|client)\s+(?:projects?)/i', $message) ||
                                  preg_match('/\b(?:for|of|we have)\s+["\']?([^"\']+)["\']?\s+(?:client|has)/i', $message) ||
                                  preg_match('/\b(?:for|of|we have)\s+["\']([^"\']+)["\']\s+client/i', $message) ||
                                  preg_match('/\b(?:we have|for)\s+(?:projects?)\s+(?:for|we have)\s+["\']?([^"\']+)["\']?/i', $message);
            
            if ($is_client_specific) {
                // FIXED: Actually handle client-specific project queries instead of skipping
                error_log('Regex: Detected client-specific project query, handling it...');
                $client_name = null;
                
                // Extract client name
                if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                    $client_name = trim($matches[1]);
                } elseif (preg_match('/\b(?:projects?)\s+(?:for|of|we have)\s+["\']?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)["\']?/i', $message, $matches)) {
                    $client_name = trim($matches[1]);
                } elseif (preg_match('/\b(?:for|of|we have)\s+["\']?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)["\']?/i', $message, $matches)) {
                    $client_name = trim($matches[1]);
                }
                
                $client_name = $this->normalize_client_name_input($client_name);
                
                if (!empty($client_name)) {
                    try {
                        $db = \Config\Database::connect();
                        $client_row = $this->find_client_row_by_name($db, $client_name);
                        if ($client_row) {
                            $client_id = $client_row->id;
                            $actual_client_name = $client_row->company_name;
                            
                            $projects_table = $db->prefixTable('projects');
                            $sql = "SELECT COUNT(*) as count FROM $projects_table WHERE deleted = 0 AND client_id = $client_id";
                            $result = $db->query($sql)->getRow();
                            $count = $result->count ?? 0;
                            
                            error_log('Regex: Client-specific project count: ' . $count . ' for client: ' . $actual_client_name);
                            return "You have {$count} project" . ($count != 1 ? 's' : '') . " for {$actual_client_name}.";
                        } else {
                            error_log('Regex: Client not found: ' . $client_name);
                            return "I couldn't find a client named '{$client_name}'. Please check the spelling and try again.";
                        }
                    } catch (\Exception $e) {
                        error_log('Error in client-specific project count: ' . $e->getMessage());
                        error_log('Error trace: ' . $e->getTraceAsString());
                    } catch (\Error $e) {
                        error_log('Fatal error in client-specific project count: ' . $e->getMessage());
                    }
                }
                // If extraction failed, continue to pattern matching
            } elseif (preg_match('/\b(?:status|on)\s+(?:hold|open|closed|active|inactive)/i', $message)) {
                // FIXED: Actually handle status-based project queries instead of skipping
                error_log('Regex: Detected status-based project query, handling it...');
                $status = $this->extract_status($message);
                
                if (!empty($status)) {
                    try {
                        error_log('Regex: Extracted status: ' . $status);
                        $result = $this->get_project_count($status);
                        if ($result && !empty(trim($result))) {
                            error_log('Regex: Status-based project count returned: ' . substr($result, 0, 100));
                            return $result;
                        }
                    } catch (\Exception $e) {
                        error_log('Error in status-based project count: ' . $e->getMessage());
                        error_log('Error trace: ' . $e->getTraceAsString());
                    } catch (\Error $e) {
                        error_log('Fatal error in status-based project count: ' . $e->getMessage());
                    }
                }
                // If extraction failed, continue to pattern matching
            } elseif (preg_match('/open/i', $message)) {
                return $this->get_project_count('open');
            } elseif (preg_match('/closed/i', $message)) {
                return $this->get_project_count('closed');
            } else {
                // Generic "how many projects" query - handle it
                error_log('Regex: Handling generic project count query: ' . $message);
                try {
                    $result = $this->get_project_count('all');
                    if ($result && !empty(trim($result))) {
                        error_log('Regex: get_project_count returned: ' . substr($result, 0, 100));
                        return $result;
                    } else {
                        error_log('Regex: get_project_count returned empty result');
                        // Continue to pattern matching at end of function
                    }
                } catch (\Exception $e) {
                    error_log('Error in get_project_count: ' . $e->getMessage());
                    error_log('Error trace: ' . $e->getTraceAsString());
                    // Continue to pattern matching at end of function
                } catch (\Error $e) {
                    error_log('Fatal error in get_project_count: ' . $e->getMessage());
                    error_log('Fatal error trace: ' . $e->getTraceAsString());
                    // Continue to pattern matching at end of function
                }
            }
            }
        }
        
        // Client count (must come AFTER project/invoice/task count to avoid conflicts)
        // CRITICAL: Skip if query is about projects/invoices/tasks for a client
        $is_about_projects_invoices_tasks = preg_match('/\b(?:projects?|invoices?|tasks?)\s+(?:for|of)\s+["\']?([^"\']+)["\']?/i', $message) ||
                                            preg_match('/["\']([^"\']+)["\']\s+(?:client|has)\s+(?:projects?|invoices?|tasks?)/i', $message) ||
                                            preg_match('/\b(?:how many|count|total)\s+(?:projects?|invoices?|tasks?)/i', $message) ||
                                            preg_match('/\b(?:for|of)\s+["\']([^"\']+)["\']\s+client/i', $message);
        
        if (preg_match('/\b(how many|total|count|number of).*client|\bclient.*\b(count|total|how many|number)/i', $message) && !$is_about_projects_invoices_tasks) {
            return $this->get_client_count();
        }
        
        // Task count queries (must come before task list)
        if (preg_match('/\b(how many|total|count|number of).*task|\btask.*\b(count|total|how many|number)/i', $message)) {
            if (preg_match('/my task|pending/i', $message)) {
                return $this->get_task_info('my_pending');
            } elseif (preg_match('/due today/i', $message)) {
                return $this->get_task_info('due_today');
            } else {
                return $this->get_task_info('my_tasks');
            }
        }
        
        // Task list queries (names) - improved to catch simple "tasks" query and variations
        if (preg_match('/\btask/i', $message) && !preg_match('/\b(how many|total|count|number of)/i', $message)) {
            $trimmed = trim(strtolower($message));
            // Match variations: "tasks", "show me tasks", "I need tasks", "give me tasks", "what are my tasks", etc.
            if (preg_match('/^(task|tasks)$/i', $trimmed) ||
                preg_match('/\b(show|list|display|get|fetch|give|need|want|see|tell|can you|please).*\btask/i', $message) ||
                preg_match('/\btask.*\b(name|title|list|show|display|all|whole|entire|recent|top|latest|last)/i', $message) ||
                preg_match('/\b(name|title).*\btask/i', $message) ||
                preg_match('/\bwhat.*\btask/i', $message)) {
                // Extract number if asking for "recent 3 tasks", "top 5 tasks", "latest 4 tasks", "last 2 tasks"
                $limit = null;
                if (preg_match('/\b(recent|top|latest|last)\s+(\d+)\s+task/i', $message, $matches)) {
                    $limit = intval($matches[2]);
                } elseif (preg_match('/\b(recent|top|latest|last)\s+task/i', $message)) {
                    $limit = 1; // "recent task" = 1 task
                }
                
                // Extract status if mentioned
                $status = null;
                if (preg_match('/\b(to do|to_do|todo)\b/i', $message)) {
                    $status = 'to_do';
                } elseif (preg_match('/\b(in progress|in_progress)\b/i', $message)) {
                    $status = 'in_progress';
                } elseif (preg_match('/\b(done|completed)\b/i', $message)) {
                    $status = 'done';
                }
                
                // Extract period if mentioned
                $period = null;
                if (preg_match('/\bthis month\b/i', $message)) {
                    $period = 'this_month';
                } elseif (preg_match('/\bthis year\b/i', $message)) {
                    $period = 'this_year';
                } elseif (preg_match('/\blast month\b/i', $message)) {
                    $period = 'last_month';
                }
                
                // Check if user wants ALL tasks (not just their own)
                $show_all = preg_match('/\b(all|whole|entire|every)\s+task/i', $message) || 
                           preg_match('/\btask.*\b(all|whole|entire|every)/i', $message) ||
                           preg_match('/\b(list|show|give|display|get|fetch)\s+(all|whole|entire|every)\s+task/i', $message);
                
                if ($show_all) {
                    // Use 'all_tasks' type which won't filter by assigned_to
                    return $this->get_task_list('all_tasks', false, $limit, $status, null, null, $period);
                } elseif (preg_match('/my task|pending/i', $message)) {
                    return $this->get_task_list('my_pending', false, $limit, $status, null, null, $period);
            } elseif (preg_match('/due today/i', $message)) {
                    return $this->get_task_list('due_today', false, $limit, $status, null, null, $period);
            } else {
                    return $this->get_task_list('my_tasks', false, $limit, $status, null, null, $period);
                }
            }
        }
        
        // Client-specific invoice/task queries with date filters (MUST come before other client queries)
        // Match: "This month all invoices of Easy Padhai", "This month all Task"
        if (preg_match('/\b(this month|this year|last month).*\b(all|invoices?|tasks?)/i', $message) ||
            preg_match('/\b(all|invoices?|tasks?).*\b(this month|this year|last month)/i', $message)) {
            $period = 'all';
            if (preg_match('/this month/i', $message)) {
                $period = 'this_month';
            } elseif (preg_match('/this year/i', $message)) {
                $period = 'this_year';
            } elseif (preg_match('/last month/i', $message)) {
                $period = 'last_month';
            }
            
            // Check if it's for a specific client
            $client_name = '';
            if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                $client_name = trim($matches[1]);
            } elseif (preg_match('/\b(of|for)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message, $matches)) {
                $client_name = trim($matches[2]);
                // Remove common words
                $client_name = preg_replace('/\b(client|Client|all|invoices?|tasks?)\b/i', '', $client_name);
                $client_name = trim($client_name);
            }
            
            if (!empty($client_name)) {
                // Client-specific query
                if (preg_match('/\binvoice/i', $message)) {
                    try {
                        error_log('Regex matched client invoice list with date: ' . $message);
                        return $this->get_invoice_list_by_client(array('client_name' => $client_name, 'period' => $period), false);
                    } catch (\Exception $e) {
                        error_log('Error in get_invoice_list_by_client: ' . $e->getMessage());
                    }
                } elseif (preg_match('/\btask/i', $message)) {
                    try {
                        error_log('Regex matched client task list with date: ' . $message);
                        return $this->get_task_list_by_client(array('client_name' => $client_name, 'period' => $period), false);
                    } catch (\Exception $e) {
                        error_log('Error in get_task_list_by_client: ' . $e->getMessage());
                    }
                }
            } else {
                // General query without client
                if (preg_match('/\btask/i', $message)) {
                    try {
                        error_log('Regex matched task list with date: ' . $message);
                        return $this->get_task_list('my_tasks', false); // Could add period support later
                    } catch (\Exception $e) {
                        error_log('Error in get_task_list: ' . $e->getMessage());
                    }
                }
            }
        }
        
        // Client-specific invoice/task list queries (MUST come before client list)
        // Match: "Easy Padhai Client all invoices", "Show me task of Easy Padhai", "ACM Client all invoices"
        if (preg_match('/["\']([^"\']+)["\']\s+(client|Client).*\b(all|invoices?)/i', $message, $matches) ||
            preg_match('/\b(show|list|all|give).*\b(task|tasks?|invoice|invoices?)\s+(of|for)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message, $matches) ||
            preg_match('/\b(task|tasks?|invoice|invoices?)\s+(of|for)\s+["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message, $matches) ||
            preg_match('/["\']?([A-Za-z0-9\s\.]+)["\']?\s+(client|Client).*\b(all|invoices?|tasks?)/i', $message, $matches)) {
            $client_name = '';
            // Try to extract from various patterns
            if (isset($matches[1]) && !empty($matches[1]) && !preg_match('/^(client|Client|all|invoices?|tasks?)$/i', trim($matches[1]))) {
                $client_name = trim($matches[1]);
            } elseif (isset($matches[3]) && !empty($matches[3]) && !preg_match('/^(of|for|client|Client)$/i', trim($matches[3]))) {
                $client_name = trim($matches[3]);
            } elseif (isset($matches[4]) && !empty($matches[4]) && !preg_match('/^(of|for|client|Client)$/i', trim($matches[4]))) {
                $client_name = trim($matches[4]);
            }
            
            // Clean up client name (remove common words)
            if (!empty($client_name)) {
                $client_name = preg_replace('/\b(client|Client|all|invoices?|tasks?|of|for)\b/i', '', $client_name);
                $client_name = trim($client_name);
            }
            
            if (!empty($client_name) && strlen($client_name) > 1) {
                if (preg_match('/\binvoice/i', $message)) {
                    try {
                        error_log('Regex matched client invoice list: ' . $message . ', client: ' . $client_name);
                        return $this->get_invoice_list_by_client(array('client_name' => $client_name), false);
                    } catch (\Exception $e) {
                        error_log('Error in get_invoice_list_by_client: ' . $e->getMessage());
                    }
                } elseif (preg_match('/\btask/i', $message)) {
                    try {
                        error_log('Regex matched client task list: ' . $message . ', client: ' . $client_name);
                        return $this->get_task_list_by_client(array('client_name' => $client_name), false);
                    } catch (\Exception $e) {
                        error_log('Error in get_task_list_by_client: ' . $e->getMessage());
                    }
                }
            }
        }
        
        // Client-specific invoice total queries (MUST come before client list to avoid conflicts)
        // Match: "Easy Padhai total amount", "client X all paid amount", "total amount of X invoices"
        // IMPROVED: Now includes "how much" as equivalent to "total/amount"
        if (preg_match('/\b(how much|total|amount|money|paid amount|all paid|invoiced|billed|revenue).*\b(client|invoice|for)/i', $message) || 
            preg_match('/\b(client|invoice|for).*\b(how much|total|amount|money|paid amount|all paid|invoiced|billed|revenue)/i', $message) ||
            preg_match('/["\']([^"\']+)["\'].*\b(how much|total|amount|money|paid|invoices?|invocies?|invoiced|billed)/i', $message) ||
            preg_match('/\b(how much|total|amount|money|paid|invoiced|billed)\s+(?:has been|was|is)\s+(?:invoiced|billed|generated)\s+(?:for|of)\s+["\']?([^"\']+)["\']?/i', $message) ||
            preg_match('/\b(how much|total|amount|money|paid)\s+of\s+["\']?([^"\']+)["\']?\s+(invoices?|invocies?)/i', $message) ||
            preg_match('/["\']([^"\']+)["\']\s+client\s+.*\b(paid|amount|total|money|how much)/i', $message) ||
            preg_match('/\b(how much|total|amount)\s+(?:invoiced|billed|generated)\s+(?:for|of)\s+(?:client\s+)?["\']?([^"\']+)["\']?/i', $message)) {
            // Extract client name from quotes or after client keyword
            $client_name = '';
            // First try to get from quotes
            if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                $client_name = trim($matches[1]);
            } 
            // Then try "how much invoiced for client X" pattern (IMPROVED)
            elseif (preg_match('/\b(how much|total|amount|money|paid|invoiced|billed)\s+(?:has been|was|is)?\s*(?:invoiced|billed|generated)?\s+(?:for|of)\s+(?:client\s+)?["\']?([A-Za-z0-9\s\.]+)["\']?/i', $message, $matches)) {
                $client_name = trim($matches[2]);
                // Handle "for for" (double "for") - remove duplicate
                $client_name = preg_replace('/\bfor\s+for\b/i', 'for', $client_name);
                // Remove leading "for" if present (from "for client X" pattern)
                $client_name = preg_replace('/^for\s+/i', '', $client_name);
                $client_name = trim($client_name);
            } 
            // Then try "total amount of X invoices" pattern
            elseif (preg_match('/\b(how much|total|amount|money|paid)\s+of\s+["\']?([A-Za-z0-9\s\.]+)["\']?\s+(invoices?|invocies?)/i', $message, $matches)) {
                $client_name = trim($matches[2]);
            }
            // Then try "X client all paid amount" pattern
            elseif (preg_match('/["\']?([A-Za-z0-9\s\.]+)["\']?\s+client\s+.*\b(paid|amount|total|money|all)/i', $message, $matches)) {
                $client_name = trim($matches[1]);
            }
            // Then try "client X total" pattern (IMPROVED to handle "for for")
            elseif (preg_match('/\b(client|for|from)\s+["\']?([A-Za-z0-9\s\.]+)["\']?(?:\s+(?:for|total|amount|money|paid|invoices?|invocies?))?/i', $message, $matches)) {
                $client_name = trim($matches[2]);
                // Handle "for for" (double "for") - remove duplicate
                $client_name = preg_replace('/\bfor\s+for\b/i', 'for', $client_name);
                // Remove leading "for" if present
                $client_name = preg_replace('/^for\s+/i', '', $client_name);
                $client_name = trim($client_name);
            }
            
            // Clean up client name (remove common words)
            if (!empty($client_name)) {
                $client_name = preg_replace('/\b(client|Client|total|amount|money|paid|invoices?|invocies?|all)\b/i', '', $client_name);
                // Remove leading "for" if present
                $client_name = preg_replace('/^for\s+/i', '', $client_name);
                $client_name = trim($client_name);
            }
            
            if (!empty($client_name)) {
                try {
                    error_log('Regex matched client invoice total query: ' . $message . ', client: ' . $client_name);
                    $result = $this->get_invoice_total_by_client(array('client_name' => $client_name), false);
                    if ($result && !empty(trim($result))) {
                        return $result;
                    }
                } catch (\Exception $e) {
                    error_log('Error in get_invoice_total_by_client: ' . $e->getMessage());
                    error_log('Error trace: ' . $e->getTraceAsString());
                } catch (\Error $e) {
                    error_log('Fatal error in get_invoice_total_by_client: ' . $e->getMessage());
                    error_log('Fatal error trace: ' . $e->getTraceAsString());
                }
            }
        }
        
        // Client list queries (names) - only if NOT asking for count or total/amount
        // Match simple queries like "clients", "give me clients", "show clients", "name of clients", etc.
        // BUT exclude if asking for total/amount/money/paid for a specific client
        $has_client_specific_money_query = preg_match('/["\']([^"\']+)["\'].*\b(total|amount|money|paid|invoices?)/i', $message) ||
                                           preg_match('/\b(total|amount|money|paid)\s+of\s+["\']?([^"\']+)["\']?\s+(invoices?|invocies?)/i', $message);
        
        if (preg_match('/\bclient/i', $message) && !preg_match('/\b(how many|total|count|number of|amount|money|paid)/i', $message) && !$has_client_specific_money_query) {
            // If it's just "client" or "clients" or starts with it, return list
            $trimmed = trim(strtolower($message));
            // Special case: "Is there X in client list" or "Is X in client list" or "Is X client?" - should check and return yes/no
            // Match: "Is there 'Easy Padhai' in client list", "Is 'easy Padhai' in client list", "Is 'easy padhai' client?"
            if (preg_match('/\bis\s+(?:there\s+)?["\']([^"\']+)["\']\s+in\s+(the\s+)?client/i', $message, $matches) ||
                preg_match('/\bis\s+["\']([^"\']+)["\']\s+in\s+(the\s+)?client/i', $message, $matches) ||
                preg_match('/\bis\s+["\']([^"\']+)["\']\s+(?:a\s+)?client\??/i', $message, $matches)) {
                $check_client = trim($matches[1]);
                try {
                    $db = \Config\Database::connect();
                    if (!$db) {
                        throw new \Exception('Database connection failed');
                    }
                    $clients_table = $db->prefixTable('clients');
                    $client_name_escaped = $db->escapeLikeString($check_client);
                    $check_sql = "SELECT company_name FROM $clients_table WHERE deleted = 0 AND is_lead = 0 AND LOWER(company_name) LIKE LOWER('%{$client_name_escaped}%') LIMIT 1";
                    $check_result = $db->query($check_sql)->getRow();
                    if ($check_result) {
                        return "Yes, '{$check_result->company_name}' is in your client list.";
                    } else {
                        return "No, '{$check_client}' is not found in your client list.";
                    }
                } catch (\Exception $e) {
                    error_log('Error checking client existence: ' . $e->getMessage());
                }
            }
            
            // Match variations: "clients", "show me clients", "I need clients", "give me clients", etc.
            if (preg_match('/^(client|clients)$/i', $trimmed) ||
                preg_match('/\b(show|list|display|get|fetch|give|need|want|see|tell|can you|please).*\bclient/i', $message) ||
                preg_match('/\bclient.*\b(name|list|show|display|all|whole|entire|recent|top|latest)/i', $message) ||
                preg_match('/\b(give|show|list|display|get|fetch).*\bclient/i', $message) ||
                preg_match('/\bname.*\b(client|clients)/i', $message) ||
                preg_match('/\b(client|clients).*\bname/i', $message) ||
                preg_match('/\bname\s+of\s+(the\s+)?(client|clients)/i', $message) ||
                preg_match('/\bthe\s+client/i', $message)) {
                try {
                    error_log('Regex matched client query: ' . $message);
                    return $this->get_client_list();
                } catch (\Exception $e) {
                    error_log('Error in get_client_list: ' . $e->getMessage());
                    log_message('error', 'Error in get_client_list: ' . $e->getMessage());
                    return "I encountered an error getting the client list. Please try again.";
                }
            }
        }
        
        // Lead count queries (must come before lead list)
        // Check for status-specific queries first - extract status from message
        if (preg_match('/\b(how many|total|count|number of).*lead/i', $message) || preg_match('/\blead.*\b(count|total|how many|number)/i', $message)) {
            // Try to extract status from message
            $status = 'all';
            if (preg_match("/status\s+['\"]?(\w+)['\"]?/i", $message, $matches)) {
                $status = strtolower($matches[1]);
            } elseif (preg_match("/['\"](\w+)['\"]\s+status/i", $message, $matches)) {
                $status = strtolower($matches[1]);
            } elseif (preg_match("/status\s+(\w+)/i", $message, $matches)) {
                $status = strtolower($matches[1]);
            } elseif (preg_match("/\b(won|lost|new|qualified|discussion|negotiation|contacted)\b/i", $message, $matches)) {
                $status = strtolower($matches[1]);
            }
            
            if ($status !== 'all') {
                error_log('Regex fallback: Extracted status "' . $status . '" from message: ' . $message);
                return $this->get_lead_count($status, 'all', false);
            } else {
                // No status specified, return all leads count
                return $this->get_lead_count_from_params(array(), false);
            }
        }
        
        // Client-specific invoice total queries (MUST come before client list to avoid conflicts)
        // Match: "Easy Padhai total amount", "client X all paid amount", "total amount of X invoices"
        if (preg_match('/\b(total|amount|money|paid amount|all paid).*\b(client|invoice)/i', $message) || 
            preg_match('/\b(client|invoice).*\b(total|amount|money|paid amount|all paid)/i', $message)) {
            // Extract client name from quotes or after client keyword
            $client_name = '';
            if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                $client_name = $matches[1];
            } elseif (preg_match('/\b(client|for|from)\s+([A-Za-z0-9\s]+?)(?:\s+(?:total|amount|money|paid|invoices?|invocies?))?/i', $message, $matches)) {
                $client_name = trim($matches[2]);
            } elseif (preg_match('/^["\']?([A-Za-z0-9\s]+)["\']?\s+(?:client|invoices?|invocies?)\s+(?:total|amount|money|paid)/i', $message, $matches)) {
                $client_name = trim($matches[1]);
            }
            
            if (!empty($client_name)) {
                try {
                    error_log('Regex matched client invoice total query: ' . $message . ', client: ' . $client_name);
                    return $this->get_invoice_total_by_client(array('client_name' => $client_name), false);
                } catch (\Exception $e) {
                    error_log('Error in get_invoice_total_by_client: ' . $e->getMessage());
                }
            }
        }
        
        // Lead status queries - MUST come BEFORE general lead list queries
        // Match: "lead status won", "leads with status won", "give me lead that status 'won'", "list of leads name status won", etc.
        if (preg_match('/\blead.*\bstatus/i', $message) || preg_match('/\bstatus.*\blead/i', $message) || preg_match('/\blist.*\blead.*\bstatus/i', $message)) {
            // Extract status from quoted or unquoted string - prioritize exact status keywords
            $status = null;
            // First, try to match known status keywords
            if (preg_match('/\b(new|contacted|qualified|discussion|negotiation|won|lost)\b/i', $message, $matches)) {
                $status = strtolower(trim($matches[1]));
            } elseif (preg_match('/status\s+["\']([^"\']+)["\']/i', $message, $matches)) {
                $status = strtolower(trim($matches[1]));
            } elseif (preg_match('/status\s+(\w+)/i', $message, $matches)) {
                $status = strtolower(trim($matches[1]));
            }
            
            if ($status) {
                try {
                    error_log('Regex matched lead status query: ' . $message . ', extracted status: ' . $status);
                    return $this->get_lead_list_by_status(array('status' => $status), false);
                } catch (\Exception $e) {
                    error_log('Error in get_lead_list_by_status: ' . $e->getMessage());
                    error_log('Error trace: ' . $e->getTraceAsString());
                    return "I encountered an error. Please try again.";
                } catch (\Error $e) {
                    error_log('Fatal error in get_lead_list_by_status: ' . $e->getMessage());
                    return "I encountered a fatal error. Please try again.";
                }
            }
        }
        
        // Lead list queries (names) - match simple queries like "leads", "lead", "lead names", etc.
        // This should catch: "leads", "lead", "lead names", "name of leads", "list leads", etc.
        if (preg_match('/\blead/i', $message) && !preg_match('/\b(how many|total|count|number of)/i', $message)) {
            $trimmed = trim(strtolower($message));
            // Match simple "lead" or "leads" or any variation asking for list
            if (preg_match('/^(lead|leads)$/i', $trimmed) ||
                preg_match('/^(give|show|list|display|get|fetch).*\blead/i', $trimmed) ||
                preg_match('/\blead.*\b(name|list|show|display|all|recent|top|latest)/i', $message) ||
                preg_match('/\b(give|show|list|display|get|fetch).*\blead/i', $message) ||
                preg_match('/\bname.*\blead/i', $message) ||
                preg_match('/\blead.*\bname/i', $message) ||
                preg_match('/\bthe\s+lead/i', $message)) {
                try {
                    error_log('Regex matched lead query: ' . $message);
                    return $this->get_lead_list();
                } catch (\Exception $e) {
                    error_log('Error in get_lead_list: ' . $e->getMessage());
                    log_message('error', 'Error in get_lead_list: ' . $e->getMessage());
                    return "I encountered an error getting the lead list. Please try again.";
                }
            }
        }
        
        // Project list queries (names)
        if (preg_match('/\bproject/i', $message) && !preg_match('/\b(how many|total|count|number of)/i', $message)) {
            if (preg_match('/project.*name|name.*project|list.*project|show.*project|\b(give|show|list|display|get|fetch).*\bproject/i', $message) ||
                preg_match('/^project/i', trim($message)) ||
                preg_match('/^projects/i', trim($message))) {
                if (preg_match('/open/i', $message)) {
                    return $this->get_project_list('open');
                } elseif (preg_match('/closed/i', $message)) {
                    return $this->get_project_list('closed');
                } else {
                    return $this->get_project_list('all');
                }
            }
        }
        
        // Invoice list queries (names and amounts) - improved pattern matching
        if (preg_match('/\binvoice/i', $message)) {
            // Check if asking for list/names/amounts (not just count)
            if (preg_match('/\b(list|show|display|get|fetch|see|view|all|recent|top|latest|invoice.*amount|amount.*invoice|invoice.*name|name.*invoice)\b/i', $message)) {
                // Extract number if asking for "top 3" or "latest 5" etc
                $limit = null;
                if (preg_match('/\b(top|latest|recent|last)\s+(\d+)/i', $message, $matches)) {
                    $limit = intval($matches[2]);
                }
                
                if (preg_match('/this month/i', $message)) {
                    return $this->get_invoice_list('this_month', 'all', false, $limit);
                } elseif (preg_match('/this year/i', $message)) {
                    return $this->get_invoice_list('this_year', 'all', false, $limit);
                } elseif (preg_match('/last month/i', $message)) {
                    return $this->get_invoice_list('last_month', 'all', false, $limit);
                } elseif (preg_match('/\b(unpaid|not paid|pending payment)\b/i', $message)) {
                    return $this->get_invoice_list('all', 'unpaid', false, $limit);
                } elseif (preg_match('/\b(paid)\b/i', $message)) {
                    return $this->get_invoice_list('all', 'paid', false, $limit);
                } else {
                    // Default: show all invoices
                    return $this->get_invoice_list('all', 'all', false, $limit);
                }
            } else {
                // Count queries
                if (preg_match('/this month/i', $message)) {
                    return $this->get_invoice_count('this_month');
                } elseif (preg_match('/this year/i', $message)) {
                    return $this->get_invoice_count('this_year');
                } elseif (preg_match('/last month/i', $message)) {
                    return $this->get_invoice_count('last_month');
                } elseif (preg_match('/\b(unpaid|not paid)\b/i', $message)) {
                    return $this->get_invoice_count('all'); // Will filter by status in method
                } else {
                    return $this->get_invoice_count('all');
                }
            }
        }
        
        // If we reach here, try pattern matching BEFORE showing help message
        // This ensures patterns are checked even if regex didn't match
        // Pattern matching works OFFLINE and doesn't need Groq API
        try {
            error_log('parse_and_respond: Trying pattern matching as final fallback (OFFLINE)');
            
            // Try pattern matching directly (works offline, no Groq needed)
            if ($this->pattern_learning_enabled) {
                $pattern_match = $this->match_learned_pattern($message);
                if ($pattern_match !== null) {
                    error_log('parse_and_respond: Pattern matched! Executing SQL...');
                    $sql = $pattern_match['sql'];
                    $module = $pattern_match['module'] ?? 'unknown';
                    
                    // Execute pattern SQL
                    $db_result = $this->execute_dynamic_sql($sql, $module, $message);
                    
                    if ($db_result !== false) {
                        // Update pattern usage
                        $this->update_pattern_usage($pattern_match['pattern_id']);
                        
                        // Format and return response
                        $page_info = $this->get_page_info($module);
                        
                        // Try Groq refinement first, but fallback to formatted result if Groq unavailable
                        $response = $this->refine_response_with_groq($message, $db_result, 'pattern_match', $page_info);
                        
                        // Ensure response is a string (refine_response_with_groq returns $db_result as fallback)
                        if (!is_string($response)) {
                            $response = is_string($db_result) ? $db_result : json_encode($db_result);
                        }
                        
                        error_log('parse_and_respond: Pattern matching succeeded! Response: ' . substr($response, 0, 100));
                        return $response;
                    }
                }
            }
            
            // If pattern matching failed, try dynamic SQL generation (requires Groq)
            $has_api_key = !empty($this->groq_config['groq_api_key']) || 
                          (!empty($this->groq_config['groq_api_keys']) && is_array($this->groq_config['groq_api_keys']) && count($this->groq_config['groq_api_keys']) > 0);
            
            if ($this->use_groq && $has_api_key) {
                error_log('parse_and_respond: Pattern matching failed, trying dynamic SQL generation');
                $dynamic_response = $this->try_dynamic_sql_generation($message);
                if ($dynamic_response && $dynamic_response !== "I couldn't process that query." && !empty(trim($dynamic_response))) {
                    error_log('parse_and_respond: Dynamic SQL generation succeeded');
                    return $dynamic_response;
                }
                error_log('parse_and_respond: Dynamic SQL generation failed or returned empty. Response: ' . ($dynamic_response ?? 'NULL'));
            }
        } catch (\Exception $e) {
            log_message('error', 'Pattern matching/dynamic SQL generation error in parse_and_respond: ' . $e->getMessage());
            error_log('parse_and_respond: Exception in pattern matching/dynamic SQL: ' . $e->getMessage());
        } catch (\Error $e) {
            log_message('error', 'Fatal error in pattern matching/dynamic SQL generation in parse_and_respond: ' . $e->getMessage());
            error_log('parse_and_respond: Fatal error in pattern matching/dynamic SQL: ' . $e->getMessage());
        }
        
        return "I can help you with information about invoices, clients, projects, tasks, leads, events, expenses, notes, messages, tickets, estimates, proposals, contracts, orders, subscriptions, attendance, leaves, timesheets, announcements, todo, and files. Try asking: 'How many invoices this month?', 'List of tasks', 'Client names', or 'Invoice amounts'";
    }

    private function get_invoice_count_from_params($params, $return_raw = false) {
        $period = $params['period'] ?? 'all';
        return $this->get_invoice_count($period, $return_raw);
    }

    private function get_invoice_count($period = 'all', $return_raw = false) {
        try {
            error_log('get_invoice_count called with period: ' . $period);
            $Invoices_model = model("App\Models\Invoices_model");
            
            if (!isset($Invoices_model) || !$Invoices_model) {
                throw new \Exception('Invoices_model not loaded');
            }
            
            // Get database connection
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            
            $invoices_table = $db->prefixTable('invoices');
            
            $where = "WHERE $invoices_table.deleted = 0";
            
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($invoices_table.invoice_date) = " . date('Y');
            } elseif ($period === 'last_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m', strtotime('first day of last month')) . "'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $invoices_table $where";
            error_log('Invoice count SQL: ' . $sql);
            $result = $db->query($sql)->getRow();
            $count = $result->total ?? 0;
            error_log('Invoice count result: ' . $count);
            
            if ($return_raw) {
                $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : ($period === 'last_month' ? 'last month' : 'overall'));
                return "Invoice count: {$count} invoices for period: {$period_text}";
            }
            
            $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : ($period === 'last_month' ? 'last month' : 'overall'));
            return "You have generated {$count} invoice" . ($count != 1 ? 's' : '') . " {$period_text}.";
        } catch (\Exception $e) {
            log_message('error', 'Error getting invoice count: ' . $e->getMessage());
            error_log('Error getting invoice count: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting invoice information. Please try again.";
        } catch (\Error $e) {
            log_message('error', 'Fatal error getting invoice count: ' . $e->getMessage());
            error_log('Fatal error getting invoice count: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a fatal error. Please try again.";
        }
    }

    private function get_invoice_total_from_params($params, $return_raw = false) {
        $period = $params['period'] ?? 'all';
        return $this->get_invoice_total($period, $return_raw);
    }

    private function get_invoice_total($period = 'all', $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $invoices_table = $db->prefixTable('invoices');
            
            // FIXED: Remove status filter - sum of ALL invoices, not just unpaid
            $where = "WHERE $invoices_table.deleted = 0";
            
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($invoices_table.invoice_date) = " . date('Y');
            } elseif ($period === 'last_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m', strtotime('first day of last month')) . "'";
            }
            
            $sql = "SELECT SUM($invoices_table.invoice_total) as total FROM $invoices_table $where";
            error_log('Invoice total SQL: ' . $sql);
            
            // FIXED: Add proper error handling to prevent fatal error
            $query = $db->query($sql);
            if (!$query) {
                $error = $db->error();
                error_log('Invoice total query failed: ' . (isset($error['message']) ? $error['message'] : 'Unknown error'));
                throw new \Exception('Database query failed');
            }
            
            $result = $query->getRow();
            if (!$result) {
                error_log('Invoice total query returned no result');
                $total = 0;
            } else {
            $total = $result->total ?? 0;
            }
            
            if ($return_raw) {
                $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : 'overall');
                return "Invoice total: " . to_currency($total) . " for period: {$period_text}";
            }
            
            $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : ($period === 'last_month' ? 'last month' : 'overall'));
            return "Total invoice value {$period_text} is " . to_currency($total) . ".";
        } catch (\Exception $e) {
            error_log('Error getting invoice total: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            log_message('error', 'Error getting invoice total: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting invoice total. Please try again.";
        } catch (\Error $e) {
            error_log('Fatal error getting invoice total: ' . $e->getMessage());
            error_log('Fatal error trace: ' . $e->getTraceAsString());
            log_message('error', 'Fatal error getting invoice total: ' . $e->getMessage());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a fatal error. Please try again.";
        }
    }

    private function get_client_count($return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $clients_table = $db->prefixTable('clients');
            
            $sql = "SELECT COUNT(*) as total FROM $clients_table WHERE $clients_table.deleted = 0";
            $result = $db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "Client count: {$count} total clients";
            }
            
            return "You have {$count} client" . ($count != 1 ? 's' : '') . " in total.";
        } catch (Exception $e) {
            log_message('error', 'Error getting client count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting client information. Please try again.";
        }
    }

    private function get_project_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_project_count($status, $return_raw);
    }

    private function get_project_count($status = 'all', $return_raw = false) {
        try {
            error_log('get_project_count called with status: ' . $status);
            $db = \Config\Database::connect();
            if (!$db) {
                error_log('Database connection failed in get_project_count');
                throw new \Exception('Database connection failed');
            }
            $projects_table = $db->prefixTable('projects');
            
            $where = "WHERE $projects_table.deleted = 0";
            
            // FIXED: Handle all status values properly
            // status_id 1 = Open, 2 = Completed, 3 = Hold, 4 = Canceled
            if ($status === 'open') {
                $where .= " AND $projects_table.status_id = 1"; // status_id 1 = open
            } elseif ($status === 'closed' || $status === 'completed') {
                $where .= " AND $projects_table.status_id = 2"; // status_id 2 = completed
            } elseif ($status === 'hold' || $status === 'on hold') {
                $where .= " AND $projects_table.status_id = 3"; // status_id 3 = hold
            } elseif ($status === 'canceled' || $status === 'cancelled') {
                $where .= " AND $projects_table.status_id = 4"; // status_id 4 = canceled
            }
            
            $sql = "SELECT COUNT(*) as total FROM $projects_table $where";
            error_log('Project count SQL: ' . $sql);
            $result = $db->query($sql)->getRow();
            if (!$result) {
                error_log('Query returned no result');
                $count = 0;
            } else {
            $count = $result->total ?? 0;
            }
            error_log('Project count result: ' . $count);
            
            if ($return_raw) {
                $status_text = $status === 'open' ? 'open' : ($status === 'closed' || $status === 'completed' ? 'completed' : ($status === 'hold' || $status === 'on hold' ? 'hold' : ($status === 'canceled' || $status === 'cancelled' ? 'canceled' : 'total')));
                return "Project count: {$count} {$status_text} projects";
            }
            
            $status_text = $status === 'open' ? 'open' : ($status === 'closed' || $status === 'completed' ? 'completed' : ($status === 'hold' || $status === 'on hold' ? 'hold' : ($status === 'canceled' || $status === 'cancelled' ? 'canceled' : 'total')));
            $response = "You have {$count} {$status_text} project" . ($count != 1 ? 's' : '') . ".";
            error_log('get_project_count returning: ' . $response);
            return $response;
        } catch (\Exception $e) {
            error_log('Error getting project count: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            log_message('error', 'Error getting project count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting project information. Please try again.";
        } catch (\Error $e) {
            error_log('Fatal error getting project count: ' . $e->getMessage());
            error_log('Fatal error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered a fatal error while getting project information. Please try again.";
        }
    }

    private function get_task_info_from_params($params, $return_raw = false) {
        $type = $params['type'] ?? 'my_tasks';
        return $this->get_task_info($type, $return_raw);
    }

    private function get_task_info($type = 'my_tasks') {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $tasks_table = $db->prefixTable('tasks');
            $login_user_id = $this->login_user->id ?? 0;
            
            $where = "WHERE $tasks_table.deleted = 0";
            
            if ($type === 'my_pending' || $type === 'my_tasks') {
                $where .= " AND $tasks_table.assigned_to = $login_user_id";
            }
            
            if ($type === 'my_pending') {
                $where .= " AND $tasks_table.status_id != 3"; // not completed
            } elseif ($type === 'due_today') {
                $where .= " AND DATE($tasks_table.due_date) = '" . date('Y-m-d') . "'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $tasks_table $where";
            $result = $db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($type === 'my_pending') {
                return "You have {$count} pending task" . ($count != 1 ? 's' : '') . ".";
            } elseif ($type === 'due_today') {
                return "You have {$count} task" . ($count != 1 ? 's' : '') . " due today.";
            } else {
                return "You have {$count} task" . ($count != 1 ? 's' : '') . " assigned to you.";
            }
        } catch (\Exception $e) {
            log_message('error', 'Error getting task info: ' . $e->getMessage());
            error_log('Error getting task info: ' . $e->getMessage());
            return "I encountered an error while getting task information. Please try again.";
        } catch (\Error $e) {
            log_message('error', 'Fatal error getting task info: ' . $e->getMessage());
            error_log('Fatal error getting task info: ' . $e->getMessage());
            return "I encountered a fatal error. Please try again.";
        }
    }
    
    /**
     * Get list of task names
     */
    private function get_task_list_from_params($params, $return_raw = false) {
        $type = $params['type'] ?? 'my_tasks';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        $status = $params['status'] ?? null;
        $assigned_to = $params['assigned_to'] ?? null;
        $deadline_filter = $params['deadline_filter'] ?? null;
        $period = $params['period'] ?? null;
        return $this->get_task_list($type, $return_raw, $limit, $status, $assigned_to, $deadline_filter, $period);
    }
    
    private function get_task_list($type = 'my_tasks', $return_raw = false, $limit = null, $status = null, $assigned_to = null, $deadline_filter = null, $period = null) {
        try {
            error_log('get_task_list called with type: ' . $type . ', limit: ' . ($limit ?? 'null'));
            // Get database connection
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            
            $tasks_table = $db->prefixTable('tasks');
            $login_user_id = $this->login_user->id ?? 0;
            
            $where = "WHERE $tasks_table.deleted = 0";
            
            // Handle assigned_to parameter (overrides type-based assignment)
            if ($assigned_to) {
                // Find user ID by name
                $users_table = $db->prefixTable('users');
                $assigned_name_escaped = $db->escapeLikeString($assigned_to);
                $user_sql = "SELECT id FROM $users_table WHERE deleted = 0 AND (LOWER(CONCAT(first_name, ' ', last_name)) LIKE LOWER('%{$assigned_name_escaped}%') OR LOWER(first_name) LIKE LOWER('%{$assigned_name_escaped}%') OR LOWER(last_name) LIKE LOWER('%{$assigned_name_escaped}%')) LIMIT 1";
                $user_result = $db->query($user_sql)->getRow();
                if ($user_result) {
                    $where .= " AND $tasks_table.assigned_to = " . $user_result->id;
                }
            } elseif ($type === 'my_pending' || $type === 'my_tasks') {
                $where .= " AND $tasks_table.assigned_to = $login_user_id";
            } elseif ($type === 'all_tasks') {
                // Don't filter by assigned_to - show all tasks
                // Leave where clause as is
            }
            
            // Handle status parameter
            if ($status) {
                // Map status names to status_id
                $status_map = array(
                    'to_do' => 1,
                    'in_progress' => 2,
                    'done' => 3,
                    'completed' => 3,
                    'to do' => 1,
                    'in progress' => 2
                );
                if (isset($status_map[strtolower($status)])) {
                    $where .= " AND $tasks_table.status_id = " . $status_map[strtolower($status)];
                }
            } elseif ($type === 'my_pending') {
                $where .= " AND $tasks_table.status_id != 3"; // not completed
            }
            
            // Handle deadline filter
            if ($deadline_filter === 'after_today' || $deadline_filter === 'after today') {
                $where .= " AND $tasks_table.due_date >= CURDATE()";
            } elseif ($deadline_filter === 'before_today' || $deadline_filter === 'before today') {
                $where .= " AND $tasks_table.due_date < CURDATE()";
            } elseif ($type === 'due_today') {
                $where .= " AND DATE($tasks_table.due_date) = '" . date('Y-m-d') . "'";
            }
            
            // Handle period filter
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($tasks_table.created_at, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($tasks_table.created_at) = " . date('Y');
            } elseif ($period === 'last_month') {
                $where .= " AND DATE_FORMAT($tasks_table.created_at, '%Y-%m') = '" . date('Y-m', strtotime('first day of last month')) . "'";
            }
            
            // Use provided limit or default to 100, but order by created_at DESC for "recent" queries
            // If limit is 1, return only 1 (for "recent" without number)
            $limit_value = $limit ? intval($limit) : 100;
            $order_by = ($limit || $deadline_filter) ? "$tasks_table.created_at DESC" : "$tasks_table.title ASC";
            $sql = "SELECT $tasks_table.id, $tasks_table.title, $tasks_table.status_id, $tasks_table.due_date FROM $tasks_table $where ORDER BY $order_by LIMIT $limit_value";
            error_log('Task list SQL: ' . $sql);
            $result = $db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No tasks found" : "You don't have any tasks matching that criteria.";
            }
            
            $task_list = array();
            $task_number = 1;
            foreach ($result as $task) {
                if (!isset($task->id) || !$task->id) {
                    continue; // Skip tasks without valid ID
                }
                
                // Generate task view URL (with error handling)
                try {
                    $task_url = $this->get_page_url('tasks', array('view_id' => $task->id));
                } catch (\Exception $e) {
                    log_message('error', 'Error generating task URL: ' . $e->getMessage());
                    $task_url = $this->get_page_url('tasks'); // Fallback to list page
                }
                
                // Format as numbered list item with link
                $task_list[] = $task_number . ". " . $task->title . "\n" . $task_url;
                $task_number++;
            }
            
            // Format as numbered list with links
            $formatted_list = implode("\n\n", $task_list);
            $count = count($task_list);
            
            if ($return_raw) {
                return "Task list ({$count} tasks):\n\n" . $formatted_list;
            }
            
            if ($limit && $count >= $limit) {
                return "Here are your recent {$limit} tasks:\n\n" . $formatted_list;
            } elseif ($count > 100) {
                return "Here are your tasks (showing first 100):\n\n" . $formatted_list . "\n\nYou have more tasks in total.";
            }
            
            return "Here are your tasks:\n\n" . $formatted_list;
        } catch (\Exception $e) {
            log_message('error', 'Error getting task list: ' . $e->getMessage());
            error_log('Error getting task list: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting task list. Please try again.";
        } catch (\Error $e) {
            log_message('error', 'Fatal error getting task list: ' . $e->getMessage());
            error_log('Fatal error getting task list: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a fatal error. Please try again.";
        }
    }
    
    /**
     * Get tasks filtered by client name
     */
    private function get_task_list_by_client($params, $return_raw = false) {
        try {
            $client_name = $params['client_name'] ?? '';
            $client_name = $this->normalize_client_name_input($client_name);
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $tasks_table = $db->prefixTable('tasks');
            $clients_table = $db->prefixTable('clients');
            $projects_table = $db->prefixTable('projects');
            
            $client_row = $this->find_client_row_by_name($db, $client_name);
            
            if (!$client_row) {
                return $return_raw ? "Client not found" : "I couldn't find a client named '{$client_name}'. Please check the spelling and try again.";
            }
            
            $client_id = $client_row->id;
            $actual_client_name = $client_row->company_name;
            
            // Get optional parameters
            $limit = isset($params['limit']) ? intval($params['limit']) : 100;
            $period = $params['period'] ?? 'all'; // this_month, this_year, last_month, all
            
            // Build WHERE clause
            $where = "$tasks_table.deleted = 0 
                    AND ($tasks_table.client_id = $client_id OR $projects_table.client_id = $client_id)";
            
            // Add date period filter
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($tasks_table.created_at, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($tasks_table.created_at) = " . date('Y');
            } elseif ($period === 'last_month') {
                $where .= " AND DATE_FORMAT($tasks_table.created_at, '%Y-%m') = '" . date('Y-m', strtotime('first day of last month')) . "'";
            }
            
            // Get tasks for this client (via projects or direct client_id) - include task ID for links
            $sql = "SELECT DISTINCT $tasks_table.id, $tasks_table.title, $tasks_table.due_date, $tasks_table.created_at
                    FROM $tasks_table 
                    LEFT JOIN $projects_table ON $tasks_table.project_id = $projects_table.id
                    WHERE $where
                    ORDER BY $tasks_table.created_at DESC, $tasks_table.due_date DESC, $tasks_table.title ASC 
                    LIMIT " . intval($limit);
            
            $result = $db->query($sql)->getResult();
            
            if (empty($result)) {
                $period_text = $period !== 'all' ? " for " . str_replace('_', ' ', $period) : "";
                return $return_raw ? "No tasks found" : "No tasks found for client '{$actual_client_name}'{$period_text}.";
            }
            
            $task_list = array();
            $task_number = 1;
            foreach ($result as $task) {
                if (!isset($task->id) || !$task->id) {
                    continue; // Skip tasks without valid ID
                }
                
                try {
                $task_name = $task->title;
                    if ($task->due_date && $task->due_date !== '0000-00-00' && $task->due_date !== '0000-00-00 00:00:00') {
                    $due_date = date('d M, Y', strtotime($task->due_date));
                        $task_name .= " (Due: $due_date)";
                }
                
                // Generate task view URL (with error handling)
                try {
                    $task_url = $this->get_page_url('tasks', array('view_id' => $task->id));
                    } catch (\Exception $e) {
                    log_message('error', 'Error generating task URL: ' . $e->getMessage());
                    $task_url = $this->get_page_url('tasks'); // Fallback to list page
                }
                
                // Format as numbered list item with link
                // Format: "1. [Task Name] (URL)"
                $task_list[] = $task_number . ". " . $task_name . "\n" . $task_url;
                $task_number++;
                } catch (\Exception $e) {
                    log_message('error', 'Error formatting task: ' . $e->getMessage());
                    continue; // Skip this task if formatting fails
                }
            }
            
            if (empty($task_list)) {
                return $return_raw ? "No tasks found" : "No tasks found for client '{$actual_client_name}'.";
            }
            
            $formatted_list = implode("\n\n", $task_list);
            $count = count($task_list);
            
            if ($return_raw) {
                return "Task list for {$actual_client_name} ({$count} tasks):\n\n" . $formatted_list;
            }
            
            $period_text = $period !== 'all' ? " (" . str_replace('_', ' ', $period) . ")" : "";
            $limit_text = $limit < 100 ? " (latest {$limit})" : "";
            return "Here are the tasks for {$actual_client_name}{$period_text}{$limit_text}:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting tasks by client: ' . $e->getMessage());
            log_message('error', 'Error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        } catch (\Error $e) {
            log_message('error', 'Fatal error getting tasks by client: ' . $e->getMessage());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a system error. Please try again.";
        }
    }
    
    /**
     * Get invoices filtered by client name
     */
    private function get_invoice_list_by_client($params, $return_raw = false) {
        try {
            $client_name = $params['client_name'] ?? '';
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            // Get optional parameters
            $limit = isset($params['limit']) ? intval($params['limit']) : 100;
            $status = $params['status'] ?? 'all'; // paid, unpaid, all
            $period = $params['period'] ?? 'all'; // this_month, this_year, last_month, all
            
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $invoices_table = $db->prefixTable('invoices');
            $clients_table = $db->prefixTable('clients');
            
            // Find client ID (case-insensitive search with better matching)
            $client_name_escaped = $db->escapeLikeString($client_name);
            $client_sql = "SELECT id, company_name FROM $clients_table WHERE deleted = 0 AND LOWER(company_name) LIKE LOWER('%{$client_name_escaped}%') LIMIT 1";
            $client_result = $db->query($client_sql)->getRow();
            
            if (!$client_result) {
                return $return_raw ? "Client not found" : "I couldn't find a client named '{$client_name}'. Please check the spelling and try again.";
            }
            
            $client_id = $client_result->id;
            $actual_client_name = $client_result->company_name;
            
            // Build WHERE clause with status filter
            $where = "WHERE $invoices_table.deleted = 0 AND $invoices_table.client_id = $client_id";
            
            // Handle all invoice status types
            if ($status === 'paid' || $status === 'fully_paid') {
                // Fully paid invoices (need to check payment_received)
                $where .= " AND $invoices_table.status = 'not_paid'"; // Will filter by payment in subquery
            } elseif ($status === 'unpaid' || $status === 'not_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'";
            } elseif ($status === 'pending') {
                $where .= " AND $invoices_table.status = 'not_paid'"; // Pending = not paid
            } elseif ($status === 'partially_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'"; // Will need payment check
            } elseif ($status === 'overdue') {
                $where .= " AND $invoices_table.status = 'not_paid' AND $invoices_table.due_date < CURDATE()";
            } elseif ($status === 'draft') {
                $where .= " AND $invoices_table.status = 'draft'";
            } elseif ($status === 'cancelled' || $status === 'failed') {
                $where .= " AND $invoices_table.status = 'cancelled'";
            } elseif ($status === 'credited') {
                $where .= " AND $invoices_table.status = 'credited'";
            }
            
            // Add date period filter
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($invoices_table.invoice_date) = " . date('Y');
            } elseif ($period === 'last_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m', strtotime('first day of last month')) . "'";
            }
            
            // Get invoices - include invoice ID for links
            $sql = "SELECT $invoices_table.id, $invoices_table.display_id, $invoices_table.invoice_value, $invoices_table.invoice_date, $invoices_table.status
                    FROM $invoices_table 
                    $where
                    ORDER BY $invoices_table.invoice_date DESC 
                    LIMIT " . intval($limit);
            
            $result = $db->query($sql)->getResult();
            
            if (empty($result)) {
                $status_text = $status !== 'all' ? " with status '{$status}'" : "";
                $period_text = $period !== 'all' ? " for " . str_replace('_', ' ', $period) : "";
                return $return_raw ? "No invoices found" : "No invoices found for client '{$actual_client_name}'{$status_text}{$period_text}.";
            }
            
            $invoice_list = array();
            $invoice_number = 1;
            foreach ($result as $invoice) {
                if (!isset($invoice->id) || !$invoice->id) {
                    continue; // Skip invoices without valid ID
                }
                
                try {
                    $amount = function_exists('to_currency') ? to_currency($invoice->invoice_value ?? 0) : number_format($invoice->invoice_value ?? 0, 2);
                    $date = $invoice->invoice_date && $invoice->invoice_date !== '0000-00-00' && $invoice->invoice_date !== '0000-00-00 00:00:00' ? date('d M, Y', strtotime($invoice->invoice_date)) : 'N/A';
                $invoice_text = "{$invoice->display_id} - {$amount} - {$date}";
                
                    // Generate invoice view URL with error handling
                    try {
                $invoice_url = $this->get_page_url('invoices', array('view_id' => $invoice->id));
                    } catch (\Exception $e) {
                        log_message('error', 'Error generating invoice URL: ' . $e->getMessage());
                        $invoice_url = $this->get_page_url('invoices'); // Fallback to list page
                    }
                
                // Format as numbered list item with link
                $invoice_list[] = $invoice_number . ". " . $invoice_text . "\n" . $invoice_url;
                $invoice_number++;
                } catch (\Exception $e) {
                    log_message('error', 'Error formatting invoice: ' . $e->getMessage());
                    continue; // Skip this invoice if formatting fails
                }
            }
            
            if (empty($invoice_list)) {
                return $return_raw ? "No invoices found" : "No invoices found for client '{$actual_client_name}'.";
            }
            
            $formatted_list = implode("\n\n", $invoice_list);
            $count = count($invoice_list);
            
            if ($return_raw) {
                return "Invoice list for {$actual_client_name} ({$count} invoices):\n\n" . $formatted_list;
            }
            
            $status_text = $status !== 'all' ? " ({$status})" : "";
            $period_text = $period !== 'all' ? " (" . str_replace('_', ' ', $period) . ")" : "";
            $limit_text = $limit < 100 ? " (latest {$limit})" : "";
            return "Here are the invoices for {$actual_client_name}{$status_text}{$period_text}{$limit_text}:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting invoices by client: ' . $e->getMessage());
            log_message('error', 'Error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        } catch (\Error $e) {
            log_message('error', 'Fatal error getting invoices by client: ' . $e->getMessage());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a system error. Please try again.";
        }
    }
    
    /**
     * Get total invoice amount for a client
     */
    private function get_invoice_total_by_client($params, $return_raw = false) {
        try {
            $client_name = $params['client_name'] ?? '';
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            $client_name = $this->normalize_client_name_input($client_name);
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $invoices_table = $db->prefixTable('invoices');
            $clients_table = $db->prefixTable('clients');
            
            $client_row = $this->find_client_row_by_name($db, $client_name);
            
            if (!$client_row) {
                return $return_raw ? "Client not found" : "I couldn't find a client named '{$client_name}'. Please check the spelling and try again.";
            }
            
            $client_id = $client_row->id;
            $actual_client_name = $client_row->company_name;
            
            // Get total
            $sql = "SELECT SUM(invoice_total) as total FROM $invoices_table 
                    WHERE deleted = 0 AND client_id = $client_id";
            $result = $db->query($sql)->getRow();
            $total = $result->total ?? 0;
            
            $formatted_total = function_exists('to_currency') ? to_currency($total) : number_format($total, 2);
            
            if ($return_raw) {
                return "Total invoice amount for {$actual_client_name}: {$formatted_total}";
            }
            
            return "The total invoice amount for {$actual_client_name} is {$formatted_total}.";
            
        } catch (\Exception $e) {
            error_log('Error getting invoice total by client: ' . $e->getMessage());
            error_log('Error trace: ' . $e->getTraceAsString());
            log_message('error', 'Error getting invoice total by client: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        } catch (\Error $e) {
            error_log('Fatal error getting invoice total by client: ' . $e->getMessage());
            error_log('Fatal error trace: ' . $e->getTraceAsString());
            log_message('error', 'Fatal error getting invoice total by client: ' . $e->getMessage());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a system error. Please try again.";
        }
    }
    
    /**
     * Get leads filtered by status
     */
    private function get_lead_list_by_status($params, $return_raw = false) {
        try {
            $status = $params['status'] ?? '';
            if (empty($status)) {
                return $return_raw ? "No status provided" : "Please specify a lead status.";
            }
            
            error_log('get_lead_list_by_status called with status: ' . $status);
            
            // Get database connection
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            
            $clients_table = $db->prefixTable('clients');
            $lead_status_table = $db->prefixTable('lead_status');
            
            // Find status ID - match by title only (no key_name column exists)
            $status_escaped = $db->escapeLikeString($status);
            $status_sql = "SELECT id, title FROM $lead_status_table WHERE deleted = 0 AND LOWER(title) LIKE LOWER('%{$status_escaped}%') LIMIT 1";
            error_log('Lead status SQL: ' . $status_sql);
            $status_result = $db->query($status_sql)->getRow();
            
            if (!$status_result) {
                error_log('Lead status not found: ' . $status);
                return $return_raw ? "Status not found" : "I couldn't find a lead status '{$status}'. Available statuses: new, contacted, qualified, discussion, negotiation, won, lost.";
            }
            
            $status_id = $status_result->id;
            error_log('Found lead status ID: ' . $status_id . ' for status: ' . $status);
            
            // Get leads
            $sql = "SELECT id, company_name FROM $clients_table 
                    WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = $status_id
                    ORDER BY company_name ASC 
                    LIMIT 100";
            
            error_log('Lead list SQL: ' . $sql);
            $result = $db->query($sql)->getResult();
            
            if (empty($result)) {
                error_log('No leads found with status: ' . $status);
                return $return_raw ? "No leads found" : "No leads found with status '{$status}'.";
            }
            
            $lead_list = array();
            $lead_number = 1;
            foreach ($result as $lead) {
                if (!isset($lead->id) || !$lead->id) {
                    continue;
                }
                
                try {
                    try {
                        $lead_url = $this->get_page_url('leads', array('view_id' => $lead->id));
                    } catch (\Exception $e) {
                        $lead_url = $this->get_page_url('leads');
                    }
                    
                    $lead_list[] = $lead_number . ". " . $lead->company_name . "\n" . $lead_url;
                    $lead_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            if (empty($lead_list)) {
                return $return_raw ? "No leads found" : "No leads found with status '{$status}'.";
            }
            
            $formatted_list = implode("\n\n", $lead_list);
            $count = count($lead_list);
            
            if ($return_raw) {
                return "Lead list with status '{$status}' ({$count} leads):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} leads with status '{$status}':\n\n" . $formatted_list;
            
        } catch (\Exception $e) {
            error_log('Fatal error in get_lead_list_by_status: ' . $e->getMessage());
            error_log('Fatal error trace: ' . $e->getTraceAsString());
            log_message('error', 'Fatal error in get_lead_list_by_status: ' . $e->getMessage());
            log_message('error', 'Fatal error trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered a fatal error. Please try again.";
        } catch (\Error $e) {
            error_log('Fatal error in get_lead_list_by_status: ' . $e->getMessage());
            error_log('Fatal error trace: ' . $e->getTraceAsString());
            log_message('error', 'Fatal error in get_lead_list_by_status: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered a fatal error. Please try again.";
        } catch (\Error $e) {
            log_message('error', 'Fatal error getting leads by status: ' . $e->getMessage());
            error_log('Fatal error getting leads by status: ' . $e->getMessage());
            return $return_raw ? "Fatal error: " . $e->getMessage() : "I encountered a fatal error. Please try again.";
        }
    }
    
    /**
     * Get estimates filtered by client name
     */
    private function get_estimate_list_by_client($params, $return_raw = false) {
        try {
            $client_name = $params['client_name'] ?? '';
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            $limit = isset($params['limit']) ? intval($params['limit']) : 50;
            $status = $params['status'] ?? 'all';
            
            $Estimates_model = model("App\Models\Estimates_model");
            $Clients_model = model("App\Models\Clients_model");
            $estimates_table = $Estimates_model->db->prefixTable('estimates');
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $client_name_escaped = $Estimates_model->db->escapeLikeString($client_name);
            $client_sql = "SELECT id, company_name FROM $clients_table WHERE deleted = 0 AND LOWER(company_name) LIKE LOWER('%{$client_name_escaped}%') LIMIT 1";
            $client_result = $Clients_model->db->query($client_sql)->getRow();
            
            if (!$client_result) {
                return $return_raw ? "Client not found" : "I couldn't find a client named '{$client_name}'.";
            }
            
            $client_id = $client_result->id;
            $actual_client_name = $client_result->company_name;
            
            $where = "WHERE $estimates_table.deleted = 0 AND $estimates_table.client_id = $client_id";
            if ($status !== 'all') {
                $where .= " AND $estimates_table.status = '" . $Estimates_model->db->escapeString($status) . "'";
            }
            
            $sql = "SELECT $estimates_table.display_id, $estimates_table.status, $estimates_table.estimate_date 
                    FROM $estimates_table 
                    $where
                    ORDER BY $estimates_table.estimate_date DESC 
                    LIMIT " . intval($limit);
            
            $result = $Estimates_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No estimates found" : "No estimates found for client '{$actual_client_name}'.";
            }
            
            $estimate_list = array();
            foreach ($result as $estimate) {
                $date = $estimate->estimate_date && $estimate->estimate_date !== '0000-00-00' ? date('d M, Y', strtotime($estimate->estimate_date)) : 'N/A';
                $estimate_list[] = "{$estimate->display_id} - {$estimate->status} - {$date}";
            }
            
            $formatted_list = implode("\n", $estimate_list);
            $count = count($estimate_list);
            
            if ($return_raw) {
                return "Estimate list for {$actual_client_name} ({$count} estimates):\n" . $formatted_list;
            }
            
            return "Here are the estimates for {$actual_client_name}:\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting estimates by client: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get proposals filtered by client name
     */
    private function get_proposal_list_by_client($params, $return_raw = false) {
        try {
            $client_name = $params['client_name'] ?? '';
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            $limit = isset($params['limit']) ? intval($params['limit']) : 50;
            $status = $params['status'] ?? 'all';
            
            $Proposals_model = model("App\Models\Proposals_model");
            $Clients_model = model("App\Models\Clients_model");
            $proposals_table = $Proposals_model->db->prefixTable('proposals');
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $client_name_escaped = $Proposals_model->db->escapeLikeString($client_name);
            $client_sql = "SELECT id, company_name FROM $clients_table WHERE deleted = 0 AND LOWER(company_name) LIKE LOWER('%{$client_name_escaped}%') LIMIT 1";
            $client_result = $Clients_model->db->query($client_sql)->getRow();
            
            if (!$client_result) {
                return $return_raw ? "Client not found" : "I couldn't find a client named '{$client_name}'.";
            }
            
            $client_id = $client_result->id;
            $actual_client_name = $client_result->company_name;
            
            $where = "WHERE $proposals_table.deleted = 0 AND $proposals_table.client_id = $client_id";
            if ($status !== 'all') {
                $where .= " AND $proposals_table.status = '" . $Proposals_model->db->escapeString($status) . "'";
            }
            
            $sql = "SELECT $proposals_table.title, $proposals_table.status, $proposals_table.proposal_date 
                    FROM $proposals_table 
                    $where
                    ORDER BY $proposals_table.proposal_date DESC 
                    LIMIT " . intval($limit);
            
            $result = $Proposals_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No proposals found" : "No proposals found for client '{$actual_client_name}'.";
            }
            
            $proposal_list = array();
            foreach ($result as $proposal) {
                $date = $proposal->proposal_date && $proposal->proposal_date !== '0000-00-00' ? date('d M, Y', strtotime($proposal->proposal_date)) : 'N/A';
                $proposal_list[] = "{$proposal->title} - {$proposal->status} - {$date}";
            }
            
            $formatted_list = implode("\n", $proposal_list);
            $count = count($proposal_list);
            
            if ($return_raw) {
                return "Proposal list for {$actual_client_name} ({$count} proposals):\n" . $formatted_list;
            }
            
            return "Here are the proposals for {$actual_client_name}:\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting proposals by client: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get orders filtered by client name
     */
    private function get_order_list_by_client($params, $return_raw = false) {
        try {
            $client_name = $params['client_name'] ?? '';
            if (empty($client_name)) {
                return $return_raw ? "No client name provided" : "Please specify a client name.";
            }
            
            $limit = isset($params['limit']) ? intval($params['limit']) : 50;
            $status = $params['status'] ?? 'all';
            
            $Orders_model = model("App\Models\Orders_model");
            $Clients_model = model("App\Models\Clients_model");
            $orders_table = $Orders_model->db->prefixTable('orders');
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $client_name_escaped = $Orders_model->db->escapeLikeString($client_name);
            $client_sql = "SELECT id, company_name FROM $clients_table WHERE deleted = 0 AND LOWER(company_name) LIKE LOWER('%{$client_name_escaped}%') LIMIT 1";
            $client_result = $Clients_model->db->query($client_sql)->getRow();
            
            if (!$client_result) {
                return $return_raw ? "Client not found" : "I couldn't find a client named '{$client_name}'.";
            }
            
            $client_id = $client_result->id;
            $actual_client_name = $client_result->company_name;
            
            $where = "WHERE $orders_table.deleted = 0 AND $orders_table.client_id = $client_id";
            if ($status !== 'all') {
                $where .= " AND $orders_table.status_id = " . intval($status);
            }
            
            $sql = "SELECT $orders_table.order_id, $orders_table.order_date, $orders_table.status_id 
                    FROM $orders_table 
                    $where
                    ORDER BY $orders_table.order_date DESC 
                    LIMIT " . intval($limit);
            
            $result = $Orders_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No orders found" : "No orders found for client '{$actual_client_name}'.";
            }
            
            $order_list = array();
            foreach ($result as $order) {
                $date = $order->order_date && $order->order_date !== '0000-00-00' ? date('d M, Y', strtotime($order->order_date)) : 'N/A';
                $order_list[] = "{$order->order_id} - Status ID: {$order->status_id} - {$date}";
            }
            
            $formatted_list = implode("\n", $order_list);
            $count = count($order_list);
            
            if ($return_raw) {
                return "Order list for {$actual_client_name} ({$count} orders):\n" . $formatted_list;
            }
            
            return "Here are the orders for {$actual_client_name}:\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting orders by client: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get list of client names
     */
    private function get_client_list($return_raw = false) {
        try {
            $Clients_model = model("App\Models\Clients_model");
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $sql = "SELECT $clients_table.company_name FROM $clients_table WHERE $clients_table.deleted = 0 ORDER BY $clients_table.company_name ASC LIMIT 100";
            $result = $Clients_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No clients found" : "You don't have any clients.";
            }
            
            $client_names = array();
            foreach ($result as $client) {
                $client_names[] = $client->company_name;
            }
            
            // Format as line-separated list (one per line)
            $client_list = implode("\n", $client_names);
            $count = count($client_names);
            
            if ($return_raw) {
                return "Client list ({$count} clients):\n" . $client_list;
            }
            
            if ($count > 100) {
                return "Here are your clients (showing first 100):\n" . $client_list . "\n\nYou have more clients in total.";
            }
            
            return "Here are your clients:\n" . $client_list;
        } catch (Exception $e) {
            log_message('error', 'Error getting client list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting client list. Please try again.";
        }
    }
    
    /**
     * Get list of project names
     */
    private function get_project_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        return $this->get_project_list($status, $return_raw, $limit);
    }
    
    private function get_project_list($status = 'all', $return_raw = false, $limit = null) {
        try {
            $Projects_model = model("App\Models\Projects_model");
            $projects_table = $Projects_model->db->prefixTable('projects');
            
            $where = "WHERE $projects_table.deleted = 0";
            
            // Map status names to status_id
            if ($status === 'open') {
                $where .= " AND $projects_table.status_id = 1"; // status_id 1 = open
            } elseif ($status === 'closed' || $status === 'completed') {
                $where .= " AND $projects_table.status_id = 2"; // status_id 2 = completed
            } elseif ($status === 'hold') {
                $where .= " AND $projects_table.status_id = 3"; // status_id 3 = hold
            } elseif ($status === 'cancelled') {
                $where .= " AND $projects_table.status_id = 4"; // status_id 4 = cancelled
            }
            
            $limit_value = $limit ? intval($limit) : 100;
            $sql = "SELECT $projects_table.id, $projects_table.title FROM $projects_table $where ORDER BY $projects_table.title ASC LIMIT $limit_value";
            $result = $Projects_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No projects found" : "You don't have any projects matching that criteria.";
            }
            
            $project_list = array();
            $project_number = 1;
            foreach ($result as $project) {
                if (!isset($project->id) || !$project->id) {
                    continue;
                }
                
                try {
                    try {
                        $project_url = $this->get_page_url('projects', array('view_id' => $project->id));
                    } catch (\Exception $e) {
                        $project_url = $this->get_page_url('projects');
                    }
                    
                    $project_list[] = $project_number . ". " . $project->title . "\n" . $project_url;
                    $project_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            if (empty($project_list)) {
                return $return_raw ? "No projects found" : "You don't have any projects matching that criteria.";
            }
            
            $formatted_list = implode("\n\n", $project_list);
            $count = count($project_list);
            $status_text = $status === 'open' ? 'open' : ($status === 'closed' || $status === 'completed' ? 'completed' : ($status === 'hold' ? 'hold' : ($status === 'cancelled' ? 'cancelled' : '')));
            
            if ($return_raw) {
                return "Project list ({$count} {$status_text} projects):\n\n" . $formatted_list;
            }
            
            if ($limit && $count >= $limit) {
                return "Here are your {$limit} " . ($status_text ? $status_text . " " : "") . "projects:\n\n" . $formatted_list;
            } elseif ($count > 100) {
                return "Here are your " . ($status_text ? $status_text . " " : "") . "projects (showing first 100):\n\n" . $formatted_list . "\n\nYou have more projects in total.";
            }
            
            return "Here are your " . ($status_text ? $status_text . " " : "") . "projects:\n\n" . $formatted_list;
        } catch (Exception $e) {
            log_message('error', 'Error getting project list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting project list. Please try again.";
        }
    }
    
    /**
     * Get list of invoices with names and amounts
     */
    private function get_invoice_list_from_params($params, $return_raw = false) {
        $period = $params['period'] ?? 'all';
        $status = $params['status'] ?? 'all';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        $deadline_filter = $params['deadline_filter'] ?? null;
        return $this->get_invoice_list($period, $status, $return_raw, $limit, $deadline_filter);
    }
    
    private function get_invoice_list($period = 'all', $status = 'all', $return_raw = false, $limit = null, $deadline_filter = null) {
        try {
            $Invoices_model = model("App\Models\Invoices_model");
            $invoices_table = $Invoices_model->db->prefixTable('invoices');
            $clients_table = $Invoices_model->db->prefixTable('clients');
            
            $where = "WHERE $invoices_table.deleted = 0";
            
            // Handle all invoice status types
            if ($status === 'paid' || $status === 'fully_paid') {
                // Fully paid - need to check payment_received via join
                $where .= " AND $invoices_table.status = 'not_paid'"; // Base status
            } elseif ($status === 'unpaid' || $status === 'not_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'";
            } elseif ($status === 'pending') {
                $where .= " AND $invoices_table.status = 'not_paid'"; // Pending = not paid
            } elseif ($status === 'partially_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'"; // Will need payment check
            } elseif ($status === 'overdue') {
                $where .= " AND $invoices_table.status = 'not_paid' AND $invoices_table.due_date < CURDATE()";
            } elseif ($status === 'draft') {
                $where .= " AND $invoices_table.status = 'draft'";
            } elseif ($status === 'cancelled' || $status === 'failed') {
                $where .= " AND $invoices_table.status = 'cancelled'";
            } elseif ($status === 'credited') {
                $where .= " AND $invoices_table.status = 'credited'";
            }
            
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($invoices_table.invoice_date) = " . date('Y');
            } elseif ($period === 'last_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m', strtotime('first day of last month')) . "'";
            }
            
            // Handle deadline filter
            if ($deadline_filter === 'after_today' || $deadline_filter === 'after today') {
                $where .= " AND $invoices_table.due_date >= CURDATE()";
            } elseif ($deadline_filter === 'before_today' || $deadline_filter === 'before today') {
                $where .= " AND $invoices_table.due_date < CURDATE()";
            }
            
            // Use provided limit or default to 100
            // If limit is 1 (for "recent" without number), return only 1
            $limit_value = $limit ? intval($limit) : 100;
            
            $sql = "SELECT $invoices_table.id, $invoices_table.display_id, $invoices_table.invoice_value, $invoices_table.invoice_date, $clients_table.company_name 
                    FROM $invoices_table 
                    LEFT JOIN $clients_table ON $clients_table.id = $invoices_table.client_id 
                    $where 
                    ORDER BY $invoices_table.invoice_date DESC 
                    LIMIT $limit_value";
            $result = $Invoices_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No invoices found" : "You don't have any invoices matching that criteria.";
            }
            
            $invoice_list = array();
            $invoice_number = 1;
            foreach ($result as $invoice) {
                if (!isset($invoice->id) || !$invoice->id) {
                    continue; // Skip invoices without valid ID
                }
                
                $client_name = $invoice->company_name ? $invoice->company_name : 'N/A';
                $amount = to_currency($invoice->invoice_value ?? 0);
                
                // Generate invoice view URL
                try {
                    $invoice_url = $this->get_page_url('invoices', array('view_id' => $invoice->id));
                } catch (\Exception $e) {
                    log_message('error', 'Error generating invoice URL: ' . $e->getMessage());
                    $invoice_url = $this->get_page_url('invoices'); // Fallback to list page
                }
                
                // Format as numbered list item with link
                $invoice_list[] = $invoice_number . ". " . $invoice->display_id . " (" . $client_name . ") - " . $amount . "\n" . $invoice_url;
                $invoice_number++;
            }
            
            // Format as numbered list with links (similar to tasks)
            $formatted_list = implode("\n\n", $invoice_list);
            $count = count($invoice_list);
            
            if ($return_raw) {
                return "Invoice list ({$count} invoices):\n\n" . $formatted_list;
            }
            
            if ($limit && $count >= $limit) {
                return "Here are your recent {$limit} invoices:\n\n" . $formatted_list;
            } elseif ($count > 100) {
                return "Here are your invoices (showing first 100):\n\n" . $formatted_list . "\n\nYou have more invoices in total.";
            }
            
            return "Here are your invoices:\n\n" . $formatted_list;
        } catch (Exception $e) {
            log_message('error', 'Error getting invoice list: ' . $e->getMessage());
            log_message('error', 'Error getting invoice list trace: ' . $e->getTraceAsString());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting invoice list. Please try again.";
        }
    }
    
    // ========== PHASE 1: NEW MODULES ==========
    
    /**
     * Get lead count
     */
    private function get_lead_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        $source = $params['source'] ?? 'all';
        return $this->get_lead_count($status, $source, $return_raw);
    }
    
    private function get_lead_count($status = 'all', $source = 'all', $return_raw = false) {
        try {
            $Clients_model = model("App\Models\Clients_model");
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $where = "WHERE $clients_table.deleted = 0 AND $clients_table.is_lead = 1";
            
            if ($status !== 'all') {
                $lead_status_table = $Clients_model->db->prefixTable('lead_status');
                $where .= " AND $clients_table.lead_status_id IN (SELECT id FROM $lead_status_table WHERE title LIKE '%$status%' AND deleted=0)";
            }
            
            if ($source !== 'all') {
                $lead_source_table = $Clients_model->db->prefixTable('lead_source');
                $where .= " AND $clients_table.lead_source_id IN (SELECT id FROM $lead_source_table WHERE title LIKE '%$source%' AND deleted=0)";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $clients_table $where";
            $result = $Clients_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "Lead count: {$count} leads";
            }
            
            return "You have {$count} lead" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting lead count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting lead information. Please try again.";
        }
    }
    
    /**
     * Get list of lead names
     */
    private function get_lead_list($return_raw = false) {
        try {
            $Clients_model = model("App\Models\Clients_model");
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $sql = "SELECT $clients_table.company_name FROM $clients_table WHERE $clients_table.deleted = 0 AND $clients_table.is_lead = 1 ORDER BY $clients_table.company_name ASC LIMIT 100";
            $result = $Clients_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No leads found" : "You don't have any leads.";
            }
            
            $lead_names = array();
            foreach ($result as $lead) {
                $lead_names[] = $lead->company_name;
            }
            
            $lead_list = implode("\n", $lead_names);
            $count = count($lead_names);
            
            if ($return_raw) {
                return "Lead list ({$count} leads):\n" . $lead_list;
            }
            
            if ($count > 100) {
                return "Here are your leads (showing first 100):\n" . $lead_list . "\n\nYou have more leads in total.";
            }
            
            return "Here are your leads:\n" . $lead_list;
        } catch (Exception $e) {
            log_message('error', 'Error getting lead list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting lead list. Please try again.";
        }
    }
    
    /**
     * Get event list
     */
    private function get_event_list_from_params($params, $return_raw = false) {
        $type = $params['type'] ?? 'upcoming';
        return $this->get_event_list($type, $return_raw);
    }
    
    private function get_event_list($type = 'upcoming', $return_raw = false) {
        try {
            $Events_model = model("App\Models\Events_model");
            $events_table = $Events_model->db->prefixTable('events');
            $login_user_id = $this->login_user->id ?? 0;
            
            $where = "WHERE $events_table.deleted = 0";
            
            $today = date('Y-m-d');
            
            if ($type === 'today') {
                $where .= " AND DATE($events_table.start_date) = '$today'";
            } elseif ($type === 'upcoming') {
                $where .= " AND DATE($events_table.start_date) >= '$today'";
            } elseif ($type === 'this_week') {
                $week_start = date('Y-m-d', strtotime('monday this week'));
                $week_end = date('Y-m-d', strtotime('sunday this week'));
                $where .= " AND DATE($events_table.start_date) BETWEEN '$week_start' AND '$week_end'";
            }
            
            // Filter by user access (simplified - show events shared with user or created by user)
            $where .= " AND ($events_table.created_by = $login_user_id OR FIND_IN_SET('all_members', $events_table.share_with) OR FIND_IN_SET('member:$login_user_id', $events_table.share_with))";
            
            $sql = "SELECT $events_table.title, $events_table.start_date, $events_table.start_time 
                    FROM $events_table 
                    $where 
                    ORDER BY $events_table.start_date ASC, $events_table.start_time ASC 
                    LIMIT 20";
            $result = $Events_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No events found" : "You don't have any events matching that criteria.";
            }
            
            $event_list = array();
            foreach ($result as $event) {
                $date = date('d M, Y', strtotime($event->start_date));
                $time = $event->start_time ? date('h:i A', strtotime($event->start_time)) : '';
                $event_list[] = $event->title . ($time ? " - $date at $time" : " - $date");
            }
            
            $event_list_str = implode("\n", $event_list);
            $count = count($event_list);
            
            if ($return_raw) {
                return "Event list ({$count} events):\n" . $event_list_str;
            }
            
            if ($count > 20) {
                return "Here are your events (showing first 20):\n" . $event_list_str . "\n\nYou have more events in total.";
            }
            
            return "Here are your events:\n" . $event_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting event list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting event list. Please try again.";
        }
    }
    
    /**
     * Get expense total
     */
    private function get_expense_total_from_params($params, $return_raw = false) {
        $period = $params['period'] ?? 'all';
        $category = $params['category'] ?? 'all';
        return $this->get_expense_total($period, $category, $return_raw);
    }
    
    private function get_expense_total($period = 'all', $category = 'all', $return_raw = false) {
        try {
            $Expenses_model = model("App\Models\Expenses_model");
            $expenses_table = $Expenses_model->db->prefixTable('expenses');
            $taxes_table = $Expenses_model->db->prefixTable('taxes');
            
            $where = "WHERE $expenses_table.deleted = 0";
            
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($expenses_table.expense_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($expenses_table.expense_date) = " . date('Y');
            }
            
            if ($category !== 'all') {
                $expense_categories_table = $Expenses_model->db->prefixTable('expense_categories');
                $where .= " AND $expenses_table.category_id IN (SELECT id FROM $expense_categories_table WHERE title LIKE '%$category%' AND deleted=0)";
            }
            
            // Calculate total with taxes
            $sql = "SELECT SUM($expenses_table.amount + 
                    IFNULL((SELECT percentage FROM $taxes_table WHERE id = $expenses_table.tax_id), 0) / 100 * $expenses_table.amount, 0) +
                    IFNULL((SELECT percentage FROM $taxes_table WHERE id = $expenses_table.tax_id2), 0) / 100 * $expenses_table.amount, 0)
                    ) as total 
                    FROM $expenses_table 
                    $where";
            $result = $Expenses_model->db->query($sql)->getRow();
            $total = $result->total ?? 0;
            
            if ($return_raw) {
                $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : 'overall');
                return "Expense total: " . to_currency($total) . " for period: {$period_text}";
            }
            
            $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : 'overall');
            return "Total expenses {$period_text} is " . to_currency($total) . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting expense total: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting expense total. Please try again.";
        }
    }
    
    /**
     * Get expense list
     */
    private function get_expense_list_from_params($params, $return_raw = false) {
        $period = $params['period'] ?? 'all';
        return $this->get_expense_list($period, $return_raw);
    }
    
    private function get_expense_list($period = 'all', $return_raw = false) {
        try {
            $Expenses_model = model("App\Models\Expenses_model");
            $expenses_table = $Expenses_model->db->prefixTable('expenses');
            $expense_categories_table = $Expenses_model->db->prefixTable('expense_categories');
            
            $where = "WHERE $expenses_table.deleted = 0";
            
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($expenses_table.expense_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($expenses_table.expense_date) = " . date('Y');
            }
            
            $sql = "SELECT $expenses_table.title, $expenses_table.amount, $expense_categories_table.title as category_title 
                    FROM $expenses_table 
                    LEFT JOIN $expense_categories_table ON $expense_categories_table.id = $expenses_table.category_id 
                    $where 
                    ORDER BY $expenses_table.expense_date DESC 
                    LIMIT 20";
            $result = $Expenses_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No expenses found" : "You don't have any expenses matching that criteria.";
            }
            
            $expense_list = array();
            foreach ($result as $expense) {
                $category = $expense->category_title ? $expense->category_title : 'Uncategorized';
                $amount = to_currency($expense->amount ?? 0);
                $expense_list[] = $expense->title . " ($category) - " . $amount;
            }
            
            $expense_list_str = implode("\n", $expense_list);
            $count = count($expense_list);
            
            if ($return_raw) {
                return "Expense list ({$count} expenses):\n" . $expense_list_str;
            }
            
            if ($count > 20) {
                return "Here are your expenses (showing first 20):\n" . $expense_list_str . "\n\nYou have more expenses in total.";
            }
            
            return "Here are your expenses:\n" . $expense_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting expense list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting expense list. Please try again.";
        }
    }
    
    /**
     * Get note count
     */
    private function get_note_count($return_raw = false) {
        try {
            $Notes_model = model("App\Models\Notes_model");
            $notes_table = $Notes_model->db->prefixTable('notes');
            $login_user_id = $this->login_user->id ?? 0;
            
            $sql = "SELECT COUNT(*) as total FROM $notes_table WHERE $notes_table.deleted = 0 AND $notes_table.created_by = $login_user_id";
            $result = $Notes_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "Note count: {$count} notes";
            }
            
            return "You have {$count} note" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting note count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting note information. Please try again.";
        }
    }
    
    /**
     * Get list of recent notes
     */
    private function get_note_list($return_raw = false) {
        try {
            $Notes_model = model("App\Models\Notes_model");
            $notes_table = $Notes_model->db->prefixTable('notes');
            $login_user_id = $this->login_user->id ?? 0;
            
            $sql = "SELECT $notes_table.title, $notes_table.created_at 
                    FROM $notes_table 
                    WHERE $notes_table.deleted = 0 AND $notes_table.created_by = $login_user_id 
                    ORDER BY $notes_table.created_at DESC 
                    LIMIT 20";
            $result = $Notes_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No notes found" : "You don't have any notes.";
            }
            
            $note_list = array();
            foreach ($result as $note) {
                $date = date('d M, Y', strtotime($note->created_at));
                $note_list[] = $note->title . " - $date";
            }
            
            $note_list_str = implode("\n", $note_list);
            $count = count($note_list);
            
            if ($return_raw) {
                return "Note list ({$count} notes):\n" . $note_list_str;
            }
            
            if ($count > 20) {
                return "Here are your notes (showing first 20):\n" . $note_list_str . "\n\nYou have more notes in total.";
            }
            
            return "Here are your notes:\n" . $note_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting note list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting note list. Please try again.";
        }
    }
    
    /**
     * Get unread message count
     */
    private function get_message_count($return_raw = false) {
        try {
            $Messages_model = model("App\Models\Messages_model");
            $messages_table = $Messages_model->db->prefixTable('messages');
            $login_user_id = $this->login_user->id ?? 0;
            
            // Get unread messages for the logged-in user
            $sql = "SELECT COUNT(*) as total FROM $messages_table 
                    WHERE $messages_table.deleted = 0 
                    AND $messages_table.to_user_id = $login_user_id 
                    AND ($messages_table.read_at IS NULL OR $messages_table.read_at = '')";
            $result = $Messages_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "Unread message count: {$count} messages";
            }
            
            return "You have {$count} unread message" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting message count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting message information. Please try again.";
        }
    }
    
    /**
     * Get ticket count
     */
    private function get_ticket_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_ticket_count($status, $return_raw);
    }
    
    private function get_ticket_count($status = 'all', $return_raw = false) {
        try {
            $Tickets_model = model("App\Models\Tickets_model");
            $tickets_table = $Tickets_model->db->prefixTable('tickets');
            
            $where = "WHERE $tickets_table.deleted = 0";
            
            if ($status === 'open') {
                $where .= " AND $tickets_table.status = 'open'";
            } elseif ($status === 'closed') {
                $where .= " AND $tickets_table.status = 'closed'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $tickets_table $where";
            $result = $Tickets_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status === 'open' ? 'open' : ($status === 'closed' ? 'closed' : 'total');
                return "Ticket count: {$count} {$status_text} tickets";
            }
            
            $status_text = $status === 'open' ? 'open' : ($status === 'closed' ? 'closed' : 'total');
            return "You have {$count} {$status_text} ticket" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting ticket count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting ticket information. Please try again.";
        }
    }
    
    /**
     * Get ticket list
     */
    private function get_ticket_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_ticket_list($status, $return_raw);
    }
    
    private function get_ticket_list($status = 'all', $return_raw = false) {
        try {
            $Tickets_model = model("App\Models\Tickets_model");
            $tickets_table = $Tickets_model->db->prefixTable('tickets');
            $ticket_types_table = $Tickets_model->db->prefixTable('ticket_types');
            
            $where = "WHERE $tickets_table.deleted = 0";
            
            if ($status === 'open') {
                $where .= " AND $tickets_table.status = 'open'";
            } elseif ($status === 'closed') {
                $where .= " AND $tickets_table.status = 'closed'";
            }
            
            $sql = "SELECT $tickets_table.title, $tickets_table.status, $ticket_types_table.title as ticket_type 
                    FROM $tickets_table 
                    LEFT JOIN $ticket_types_table ON $ticket_types_table.id = $tickets_table.ticket_type_id 
                    $where 
                    ORDER BY $tickets_table.created_at DESC 
                    LIMIT 20";
            $result = $Tickets_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No tickets found" : "You don't have any tickets matching that criteria.";
            }
            
            $ticket_list = array();
            foreach ($result as $ticket) {
                $type = $ticket->ticket_type ? $ticket->ticket_type : 'No Type';
                $status_text = ucfirst($ticket->status);
                $ticket_list[] = $ticket->title . " ($type) - $status_text";
            }
            
            $ticket_list_str = implode("\n", $ticket_list);
            $count = count($ticket_list);
            
            if ($return_raw) {
                return "Ticket list ({$count} tickets):\n" . $ticket_list_str;
            }
            
            if ($count > 20) {
                return "Here are your tickets (showing first 20):\n" . $ticket_list_str . "\n\nYou have more tickets in total.";
            }
            
            return "Here are your tickets:\n" . $ticket_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting ticket list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting ticket list. Please try again.";
        }
    }
    
    // ========== PHASE 2: SALES MODULES ==========
    
    /**
     * Get estimate count
     */
    private function get_estimate_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_estimate_count($status, $return_raw);
    }
    
    private function get_estimate_count($status = 'all', $return_raw = false) {
        try {
            $Estimates_model = model("App\Models\Estimates_model");
            $estimates_table = $Estimates_model->db->prefixTable('estimates');
            
            $where = "WHERE $estimates_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $estimates_table.status = '$status'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $estimates_table $where";
            $result = $Estimates_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status !== 'all' ? $status : 'total';
                return "Estimate count: {$count} {$status_text} estimates";
            }
            
            $status_text = $status !== 'all' ? $status : 'total';
            return "You have {$count} {$status_text} estimate" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting estimate count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting estimate information. Please try again.";
        }
    }
    
    /**
     * Get estimate list
     */
    private function get_estimate_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_estimate_list($status, $return_raw);
    }
    
    private function get_estimate_list($status = 'all', $return_raw = false) {
        try {
            $Estimates_model = model("App\Models\Estimates_model");
            $estimates_table = $Estimates_model->db->prefixTable('estimates');
            $clients_table = $Estimates_model->db->prefixTable('clients');
            $estimate_items_table = $Estimates_model->db->prefixTable('estimate_items');
            $taxes_table = $Estimates_model->db->prefixTable('taxes');
            
            $where = "WHERE $estimates_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $estimates_table.status = '$status'";
            }
            
            // Calculate estimate value with taxes
            $sql = "SELECT $estimates_table.display_id, $estimates_table.status, $clients_table.company_name,
                    (SELECT SUM(total) FROM $estimate_items_table WHERE estimate_id = $estimates_table.id AND deleted=0) as subtotal
                    FROM $estimates_table 
                    LEFT JOIN $clients_table ON $clients_table.id = $estimates_table.client_id 
                    $where 
                    ORDER BY $estimates_table.estimate_date DESC 
                    LIMIT 20";
            $result = $Estimates_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No estimates found" : "You don't have any estimates matching that criteria.";
            }
            
            $estimate_list = array();
            foreach ($result as $estimate) {
                $client_name = $estimate->company_name ? $estimate->company_name : 'N/A';
                $amount = $estimate->subtotal ? to_currency($estimate->subtotal) : 'N/A';
                $status_text = ucfirst($estimate->status);
                $estimate_list[] = $estimate->display_id . " ($client_name) - " . $amount . " - $status_text";
            }
            
            $estimate_list_str = implode("\n", $estimate_list);
            $count = count($estimate_list);
            
            if ($return_raw) {
                return "Estimate list ({$count} estimates):\n" . $estimate_list_str;
            }
            
            if ($count > 20) {
                return "Here are your estimates (showing first 20):\n" . $estimate_list_str . "\n\nYou have more estimates in total.";
            }
            
            return "Here are your estimates:\n" . $estimate_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting estimate list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting estimate list. Please try again.";
        }
    }
    
    /**
     * Get proposal count
     */
    private function get_proposal_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_proposal_count($status, $return_raw);
    }
    
    private function get_proposal_count($status = 'all', $return_raw = false) {
        try {
            $Proposals_model = model("App\Models\Proposals_model");
            $proposals_table = $Proposals_model->db->prefixTable('proposals');
            
            $where = "WHERE $proposals_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $proposals_table.status = '$status'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $proposals_table $where";
            $result = $Proposals_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status !== 'all' ? $status : 'total';
                return "Proposal count: {$count} {$status_text} proposals";
            }
            
            $status_text = $status !== 'all' ? $status : 'total';
            return "You have {$count} {$status_text} proposal" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting proposal count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting proposal information. Please try again.";
        }
    }
    
    /**
     * Get proposal list
     */
    private function get_proposal_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_proposal_list($status, $return_raw);
    }
    
    private function get_proposal_list($status = 'all', $return_raw = false) {
        try {
            $Proposals_model = model("App\Models\Proposals_model");
            $proposals_table = $Proposals_model->db->prefixTable('proposals');
            $clients_table = $Proposals_model->db->prefixTable('clients');
            $proposal_items_table = $Proposals_model->db->prefixTable('proposal_items');
            
            $where = "WHERE $proposals_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $proposals_table.status = '$status'";
            }
            
            $sql = "SELECT $proposals_table.title, $proposals_table.status, $clients_table.company_name,
                    (SELECT SUM(total) FROM $proposal_items_table WHERE proposal_id = $proposals_table.id AND deleted=0) as subtotal
                    FROM $proposals_table 
                    LEFT JOIN $clients_table ON $clients_table.id = $proposals_table.client_id 
                    $where 
                    ORDER BY $proposals_table.proposal_date DESC 
                    LIMIT 20";
            $result = $Proposals_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No proposals found" : "You don't have any proposals matching that criteria.";
            }
            
            $proposal_list = array();
            foreach ($result as $proposal) {
                $client_name = $proposal->company_name ? $proposal->company_name : 'N/A';
                $amount = $proposal->subtotal ? to_currency($proposal->subtotal) : 'N/A';
                $status_text = ucfirst($proposal->status);
                $proposal_list[] = $proposal->title . " ($client_name) - " . $amount . " - $status_text";
            }
            
            $proposal_list_str = implode("\n", $proposal_list);
            $count = count($proposal_list);
            
            if ($return_raw) {
                return "Proposal list ({$count} proposals):\n" . $proposal_list_str;
            }
            
            if ($count > 20) {
                return "Here are your proposals (showing first 20):\n" . $proposal_list_str . "\n\nYou have more proposals in total.";
            }
            
            return "Here are your proposals:\n" . $proposal_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting proposal list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting proposal list. Please try again.";
        }
    }
    
    /**
     * Get contract count
     */
    private function get_contract_count($return_raw = false) {
        try {
            $Contracts_model = model("App\Models\Contracts_model");
            $contracts_table = $Contracts_model->db->prefixTable('contracts');
            
            $sql = "SELECT COUNT(*) as total FROM $contracts_table WHERE $contracts_table.deleted = 0";
            $result = $Contracts_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "Contract count: {$count} contracts";
            }
            
            return "You have {$count} contract" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting contract count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting contract information. Please try again.";
        }
    }
    
    /**
     * Get contract list
     */
    private function get_contract_list($return_raw = false) {
        try {
            $Contracts_model = model("App\Models\Contracts_model");
            $contracts_table = $Contracts_model->db->prefixTable('contracts');
            $clients_table = $Contracts_model->db->prefixTable('clients');
            
            $sql = "SELECT $contracts_table.title, $contracts_table.end_date, $clients_table.company_name 
                    FROM $contracts_table 
                    LEFT JOIN $clients_table ON $clients_table.id = $contracts_table.client_id 
                    WHERE $contracts_table.deleted = 0 
                    ORDER BY $contracts_table.end_date ASC 
                    LIMIT 20";
            $result = $Contracts_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No contracts found" : "You don't have any contracts.";
            }
            
            $contract_list = array();
            foreach ($result as $contract) {
                $client_name = $contract->company_name ? $contract->company_name : 'N/A';
                $expiry = $contract->end_date ? date('d M, Y', strtotime($contract->end_date)) : 'No expiry';
                $contract_list[] = $contract->title . " ($client_name) - Expires: $expiry";
            }
            
            $contract_list_str = implode("\n", $contract_list);
            $count = count($contract_list);
            
            if ($return_raw) {
                return "Contract list ({$count} contracts):\n" . $contract_list_str;
            }
            
            if ($count > 20) {
                return "Here are your contracts (showing first 20):\n" . $contract_list_str . "\n\nYou have more contracts in total.";
            }
            
            return "Here are your contracts:\n" . $contract_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting contract list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting contract list. Please try again.";
        }
    }
    
    /**
     * Get order count
     */
    private function get_order_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_order_count($status, $return_raw);
    }
    
    private function get_order_count($status = 'all', $return_raw = false) {
        try {
            $Orders_model = model("App\Models\Orders_model");
            $orders_table = $Orders_model->db->prefixTable('orders');
            $order_status_table = $Orders_model->db->prefixTable('order_status');
            
            $where = "WHERE $orders_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $order_status_table.title LIKE '%$status%'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $orders_table 
                    LEFT JOIN $order_status_table ON $order_status_table.id = $orders_table.status_id 
                    $where";
            $result = $Orders_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status !== 'all' ? $status : 'total';
                return "Order count: {$count} {$status_text} orders";
            }
            
            $status_text = $status !== 'all' ? $status : 'total';
            return "You have {$count} {$status_text} order" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting order count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting order information. Please try again.";
        }
    }
    
    /**
     * Get order list
     */
    private function get_order_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_order_list($status, $return_raw);
    }
    
    private function get_order_list($status = 'all', $return_raw = false) {
        try {
            $Orders_model = model("App\Models\Orders_model");
            $orders_table = $Orders_model->db->prefixTable('orders');
            $clients_table = $Orders_model->db->prefixTable('clients');
            $order_status_table = $Orders_model->db->prefixTable('order_status');
            $order_items_table = $Orders_model->db->prefixTable('order_items');
            
            $where = "WHERE $orders_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $order_status_table.title LIKE '%$status%'";
            }
            
            $sql = "SELECT $orders_table.order_id, $order_status_table.title as status_title, $clients_table.company_name,
                    (SELECT SUM(total) FROM $order_items_table WHERE order_id = $orders_table.id AND deleted=0) as subtotal
                    FROM $orders_table 
                    LEFT JOIN $clients_table ON $clients_table.id = $orders_table.client_id 
                    LEFT JOIN $order_status_table ON $order_status_table.id = $orders_table.status_id 
                    $where 
                    ORDER BY $orders_table.order_date DESC 
                    LIMIT 20";
            $result = $Orders_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No orders found" : "You don't have any orders matching that criteria.";
            }
            
            $order_list = array();
            foreach ($result as $order) {
                $client_name = $order->company_name ? $order->company_name : 'N/A';
                $amount = $order->subtotal ? to_currency($order->subtotal) : 'N/A';
                $status_text = $order->status_title ? $order->status_title : 'No Status';
                $order_list[] = $order->order_id . " ($client_name) - " . $amount . " - $status_text";
            }
            
            $order_list_str = implode("\n", $order_list);
            $count = count($order_list);
            
            if ($return_raw) {
                return "Order list ({$count} orders):\n" . $order_list_str;
            }
            
            if ($count > 20) {
                return "Here are your orders (showing first 20):\n" . $order_list_str . "\n\nYou have more orders in total.";
            }
            
            return "Here are your orders:\n" . $order_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting order list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting order list. Please try again.";
        }
    }
    
    /**
     * Get subscription count
     */
    private function get_subscription_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_subscription_count($status, $return_raw);
    }
    
    private function get_subscription_count($status = 'all', $return_raw = false) {
        try {
            $Subscriptions_model = model("App\Models\Subscriptions_model");
            $subscriptions_table = $Subscriptions_model->db->prefixTable('subscriptions');
            
            $where = "WHERE $subscriptions_table.deleted = 0";
            
            if ($status === 'active') {
                $where .= " AND $subscriptions_table.status = 'active'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $subscriptions_table $where";
            $result = $Subscriptions_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status === 'active' ? 'active' : 'total';
                return "Subscription count: {$count} {$status_text} subscriptions";
            }
            
            $status_text = $status === 'active' ? 'active' : 'total';
            return "You have {$count} {$status_text} subscription" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting subscription count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting subscription information. Please try again.";
        }
    }
    
    /**
     * Get subscription list
     */
    private function get_subscription_list($return_raw = false) {
        try {
            $Subscriptions_model = model("App\Models\Subscriptions_model");
            $subscriptions_table = $Subscriptions_model->db->prefixTable('subscriptions');
            $clients_table = $Subscriptions_model->db->prefixTable('clients');
            $subscription_items_table = $Subscriptions_model->db->prefixTable('subscription_items');
            
            $sql = "SELECT $subscriptions_table.title, $subscriptions_table.status, $clients_table.company_name,
                    (SELECT SUM(quantity * price) FROM $subscription_items_table WHERE subscription_id = $subscriptions_table.id AND deleted=0) as total_amount
                    FROM $subscriptions_table 
                    LEFT JOIN $clients_table ON $clients_table.id = $subscriptions_table.client_id 
                    WHERE $subscriptions_table.deleted = 0 
                    ORDER BY $subscriptions_table.created_at DESC 
                    LIMIT 20";
            $result = $Subscriptions_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No subscriptions found" : "You don't have any subscriptions.";
            }
            
            $subscription_list = array();
            foreach ($result as $subscription) {
                $client_name = $subscription->company_name ? $subscription->company_name : 'N/A';
                $amount = $subscription->total_amount ? to_currency($subscription->total_amount) : 'N/A';
                $status_text = ucfirst($subscription->status);
                $subscription_list[] = $subscription->title . " ($client_name) - " . $amount . " - $status_text";
            }
            
            $subscription_list_str = implode("\n", $subscription_list);
            $count = count($subscription_list);
            
            if ($return_raw) {
                return "Subscription list ({$count} subscriptions):\n" . $subscription_list_str;
            }
            
            if ($count > 20) {
                return "Here are your subscriptions (showing first 20):\n" . $subscription_list_str . "\n\nYou have more subscriptions in total.";
            }
            
            return "Here are your subscriptions:\n" . $subscription_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting subscription list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting subscription list. Please try again.";
        }
    }
    
    // ========== PHASE 3: TEAM MODULES ==========
    
    /**
     * Get attendance list
     */
    private function get_attendance_list_from_params($params, $return_raw = false) {
        $type = $params['type'] ?? 'today';
        $member = $params['member'] ?? 'all';
        return $this->get_attendance_list($type, $member, $return_raw);
    }
    
    private function get_attendance_list($type = 'today', $member = 'all', $return_raw = false) {
        try {
            $Attendance_model = model("App\Models\Attendance_model");
            $attendance_table = $Attendance_model->db->prefixTable('attendance');
            $users_table = $Attendance_model->db->prefixTable('users');
            $login_user_id = $this->login_user->id ?? 0;
            
            $where = "WHERE $attendance_table.deleted = 0";
            
            $today = date('Y-m-d');
            
            if ($type === 'today') {
                $offset = convert_seconds_to_time_format(get_timezone_offset());
                $where .= " AND DATE(ADDTIME($attendance_table.in_time,'$offset')) = '$today'";
            }
            
            if ($member !== 'all') {
                $where .= " AND $attendance_table.user_id = (SELECT id FROM $users_table WHERE CONCAT(first_name, ' ', last_name) LIKE '%$member%' AND deleted=0 LIMIT 1)";
            }
            
            $sql = "SELECT CONCAT($users_table.first_name, ' ', $users_table.last_name) as member_name, 
                    $attendance_table.in_time, $attendance_table.out_time, $attendance_table.status
                    FROM $attendance_table 
                    LEFT JOIN $users_table ON $users_table.id = $attendance_table.user_id 
                    $where 
                    ORDER BY $attendance_table.in_time DESC 
                    LIMIT 20";
            $result = $Attendance_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No attendance records found" : "You don't have any attendance records matching that criteria.";
            }
            
            $attendance_list = array();
            foreach ($result as $attendance) {
                $in_time = date('h:i A', strtotime($attendance->in_time));
                $out_time = $attendance->out_time ? date('h:i A', strtotime($attendance->out_time)) : 'Clocked In';
                $status = $attendance->status === 'incomplete' ? 'Clocked In' : 'Completed';
                $attendance_list[] = $attendance->member_name . " - In: $in_time, Out: $out_time ($status)";
            }
            
            $attendance_list_str = implode("\n", $attendance_list);
            $count = count($attendance_list);
            
            if ($return_raw) {
                return "Attendance list ({$count} records):\n" . $attendance_list_str;
            }
            
            if ($count > 20) {
                return "Here are attendance records (showing first 20):\n" . $attendance_list_str . "\n\nYou have more records in total.";
            }
            
            return "Here are attendance records:\n" . $attendance_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting attendance list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting attendance list. Please try again.";
        }
    }
    
    /**
     * Get leave count
     */
    private function get_leave_count_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_leave_count($status, $return_raw);
    }
    
    private function get_leave_count($status = 'all', $return_raw = false) {
        try {
            $Leave_applications_model = model("App\Models\Leave_applications_model");
            $leave_applications_table = $Leave_applications_model->db->prefixTable('leave_applications');
            
            $where = "WHERE $leave_applications_table.deleted = 0";
            
            if ($status === 'pending') {
                $where .= " AND $leave_applications_table.status = 'pending'";
            } elseif ($status === 'approved') {
                $where .= " AND $leave_applications_table.status = 'approved'";
            }
            
            $sql = "SELECT COUNT(*) as total FROM $leave_applications_table $where";
            $result = $Leave_applications_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status !== 'all' ? $status : 'total';
                return "Leave count: {$count} {$status_text} leaves";
            }
            
            $status_text = $status !== 'all' ? $status : 'total';
            return "You have {$count} {$status_text} leave" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting leave count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting leave information. Please try again.";
        }
    }
    
    /**
     * Get leave list
     */
    private function get_leave_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_leave_list($status, $return_raw);
    }
    
    private function get_leave_list($status = 'all', $return_raw = false) {
        try {
            $Leave_applications_model = model("App\Models\Leave_applications_model");
            $leave_applications_table = $Leave_applications_model->db->prefixTable('leave_applications');
            $users_table = $Leave_applications_model->db->prefixTable('users');
            $leave_types_table = $Leave_applications_model->db->prefixTable('leave_types');
            
            $where = "WHERE $leave_applications_table.deleted = 0";
            
            if ($status !== 'all') {
                $where .= " AND $leave_applications_table.status = '$status'";
            }
            
            $sql = "SELECT CONCAT($users_table.first_name, ' ', $users_table.last_name) as member_name, 
                    $leave_applications_table.start_date, $leave_applications_table.end_date, 
                    $leave_applications_table.status, $leave_types_table.title as leave_type
                    FROM $leave_applications_table 
                    LEFT JOIN $users_table ON $users_table.id = $leave_applications_table.applicant_id 
                    LEFT JOIN $leave_types_table ON $leave_types_table.id = $leave_applications_table.leave_type_id 
                    $where 
                    ORDER BY $leave_applications_table.start_date DESC 
                    LIMIT 20";
            $result = $Leave_applications_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No leaves found" : "You don't have any leaves matching that criteria.";
            }
            
            $leave_list = array();
            foreach ($result as $leave) {
                $start_date = date('d M, Y', strtotime($leave->start_date));
                $end_date = date('d M, Y', strtotime($leave->end_date));
                $status_text = ucfirst($leave->status);
                $leave_type = $leave->leave_type ? $leave->leave_type : 'General';
                $leave_list[] = $leave->member_name . " - $leave_type: $start_date to $end_date ($status_text)";
            }
            
            $leave_list_str = implode("\n", $leave_list);
            $count = count($leave_list);
            
            if ($return_raw) {
                return "Leave list ({$count} leaves):\n" . $leave_list_str;
            }
            
            if ($count > 20) {
                return "Here are your leaves (showing first 20):\n" . $leave_list_str . "\n\nYou have more leaves in total.";
            }
            
            return "Here are your leaves:\n" . $leave_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting leave list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting leave list. Please try again.";
        }
    }
    
    /**
     * Get timesheet hours
     */
    private function get_timesheet_hours_from_params($params, $return_raw = false) {
        $period = $params['period'] ?? 'all';
        $project = $params['project'] ?? 'all';
        return $this->get_timesheet_hours($period, $project, $return_raw);
    }
    
    private function get_timesheet_hours($period = 'all', $project = 'all', $return_raw = false) {
        try {
            $Timesheets_model = model("App\Models\Timesheets_model");
            $timesheet_table = $Timesheets_model->db->prefixTable('project_time');
            $projects_table = $Timesheets_model->db->prefixTable('projects');
            $users_table = $Timesheets_model->db->prefixTable('users');
            
            $where = "WHERE $timesheet_table.deleted = 0";
            
            $offset = convert_seconds_to_time_format(get_timezone_offset());
            
            if ($period === 'this_week') {
                $week_start = date('Y-m-d', strtotime('monday this week'));
                $week_end = date('Y-m-d', strtotime('sunday this week'));
                $where .= " AND DATE(ADDTIME($timesheet_table.start_time,'$offset')) BETWEEN '$week_start' AND '$week_end'";
            } elseif ($period === 'this_month') {
                $where .= " AND DATE_FORMAT(ADDTIME($timesheet_table.start_time,'$offset'), '%Y-%m') = '" . date('Y-m') . "'";
            }
            
            if ($project !== 'all') {
                $where .= " AND $timesheet_table.project_id IN (SELECT id FROM $projects_table WHERE title LIKE '%$project%' AND deleted=0)";
            }
            
            // Calculate total hours
            $sql = "SELECT SUM(TIMESTAMPDIFF(SECOND, $timesheet_table.start_time, $timesheet_table.end_time) + ROUND(($timesheet_table.hours * 60), 0) * 60) as total_seconds
                    FROM $timesheet_table 
                    $where";
            $result = $Timesheets_model->db->query($sql)->getRow();
            $total_seconds = $result->total_seconds ?? 0;
            $total_hours = round($total_seconds / 3600, 2);
            
            if ($return_raw) {
                $period_text = $period === 'this_week' ? 'this week' : ($period === 'this_month' ? 'this month' : 'overall');
                return "Timesheet hours: {$total_hours} hours for period: {$period_text}";
            }
            
            $period_text = $period === 'this_week' ? 'this week' : ($period === 'this_month' ? 'this month' : 'overall');
            return "Total timesheet hours {$period_text} is {$total_hours} hours.";
        } catch (Exception $e) {
            log_message('error', 'Error getting timesheet hours: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting timesheet information. Please try again.";
        }
    }
    
    // ========== PHASE 4: OTHER MODULES ==========
    
    /**
     * Get announcement list
     */
    private function get_announcement_list($return_raw = false) {
        try {
            $Announcements_model = model("App\Models\Announcements_model");
            $announcements_table = $Announcements_model->db->prefixTable('announcements');
            $login_user_id = $this->login_user->id ?? 0;
            $user_type = $this->login_user->user_type ?? 'staff';
            
            $today = date('Y-m-d');
            $where = "WHERE $announcements_table.deleted = 0 
                      AND $announcements_table.start_date <= '$today' 
                      AND $announcements_table.end_date >= '$today'";
            
            // Filter by user access (simplified)
            if ($user_type === 'staff') {
                $where .= " AND (FIND_IN_SET('all_members', $announcements_table.share_with) OR FIND_IN_SET('member:$login_user_id', $announcements_table.share_with))";
            }
            
            $sql = "SELECT $announcements_table.title, $announcements_table.start_date, $announcements_table.end_date 
                    FROM $announcements_table 
                    $where 
                    ORDER BY $announcements_table.created_at DESC 
                    LIMIT 20";
            $result = $Announcements_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No announcements found" : "You don't have any announcements.";
            }
            
            $announcement_list = array();
            foreach ($result as $announcement) {
                $start_date = date('d M, Y', strtotime($announcement->start_date));
                $end_date = date('d M, Y', strtotime($announcement->end_date));
                $announcement_list[] = $announcement->title . " - $start_date to $end_date";
            }
            
            $announcement_list_str = implode("\n", $announcement_list);
            $count = count($announcement_list);
            
            if ($return_raw) {
                return "Announcement list ({$count} announcements):\n" . $announcement_list_str;
            }
            
            if ($count > 20) {
                return "Here are your announcements (showing first 20):\n" . $announcement_list_str . "\n\nYou have more announcements in total.";
            }
            
            return "Here are your announcements:\n" . $announcement_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting announcement list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting announcement list. Please try again.";
        }
    }
    
    /**
     * Get todo list
     */
    private function get_todo_list_from_params($params, $return_raw = false) {
        $status = $params['status'] ?? 'all';
        return $this->get_todo_list($status, $return_raw);
    }
    
    private function get_todo_list($status = 'all', $return_raw = false) {
        try {
            $Todo_model = model("App\Models\Todo_model");
            $todo_table = $Todo_model->db->prefixTable('to_do');
            $login_user_id = $this->login_user->id ?? 0;
            
            $where = "WHERE $todo_table.deleted = 0 AND $todo_table.created_by = $login_user_id";
            
            if ($status === 'pending') {
                $where .= " AND $todo_table.status = 'to_do'";
            } elseif ($status === 'completed') {
                $where .= " AND $todo_table.status = 'done'";
            }
            
            $sql = "SELECT $todo_table.title, $todo_table.status, $todo_table.start_date 
                    FROM $todo_table 
                    $where 
                    ORDER BY $todo_table.sort ASC, $todo_table.created_at DESC 
                    LIMIT 20";
            $result = $Todo_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No todo items found" : "You don't have any todo items matching that criteria.";
            }
            
            $todo_list = array();
            foreach ($result as $todo) {
                $status_text = $todo->status === 'done' ? 'Completed' : 'Pending';
                $date = $todo->start_date ? date('d M, Y', strtotime($todo->start_date)) : 'No date';
                $todo_list[] = $todo->title . " - $status_text ($date)";
            }
            
            $todo_list_str = implode("\n", $todo_list);
            $count = count($todo_list);
            
            if ($return_raw) {
                return "Todo list ({$count} items):\n" . $todo_list_str;
            }
            
            if ($count > 20) {
                return "Here are your todo items (showing first 20):\n" . $todo_list_str . "\n\nYou have more todo items in total.";
            }
            
            return "Here are your todo items:\n" . $todo_list_str;
        } catch (Exception $e) {
            log_message('error', 'Error getting todo list: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting todo list. Please try again.";
        }
    }
    
    /**
     * Get file count
     */
    private function get_file_count($return_raw = false) {
        try {
            $General_files_model = model("App\Models\General_files_model");
            $general_files_table = $General_files_model->db->prefixTable('general_files');
            $login_user_id = $this->login_user->id ?? 0;
            
            // Count files accessible to user (simplified - count files created by user or shared)
            $sql = "SELECT COUNT(*) as total FROM $general_files_table 
                    WHERE $general_files_table.deleted = 0 
                    AND ($general_files_table.uploaded_by = $login_user_id OR FIND_IN_SET('all_members', $general_files_table.share_with))";
            $result = $General_files_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "File count: {$count} files";
            }
            
            return "You have {$count} file" . ($count != 1 ? 's' : '') . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting file count: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting file information. Please try again.";
        }
    }
    
    // ========== NEW INTENT HANDLERS FOR ALL 23 PATTERNS ==========
    
    /**
     * Get tasks filtered by status
     */
    private function get_task_list_by_status($params, $return_raw = false) {
        $status = $params['status'] ?? null;
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        return $this->get_task_list('my_tasks', $return_raw, $limit, $status);
    }
    
    /**
     * Get tasks filtered by assigned team member
     */
    private function get_task_list_by_assigned($params, $return_raw = false) {
        $assigned_to = $params['assigned_to'] ?? '';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        if (empty($assigned_to)) {
            return $return_raw ? "No team member name provided" : "Please specify a team member name.";
        }
        return $this->get_task_list('my_tasks', $return_raw, $limit, null, $assigned_to);
    }
    
    /**
     * Get tasks/items related to (project, client, contract, etc.)
     */
    private function get_task_list_by_related($params, $return_raw = false) {
        $related_to = $params['related_to'] ?? '';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        if (empty($related_to)) {
            return $return_raw ? "No related entity specified" : "Please specify what it's related to (project, client, contract, etc.).";
        }
        // This will use dynamic SQL for complex relationships
        return null; // Fallback to dynamic SQL
    }
    
    /**
     * Get invoices filtered by deadline/due date
     */
    private function get_invoice_list_by_deadline($params, $return_raw = false) {
        $deadline_filter = $params['deadline_filter'] ?? 'after_today';
        $status = $params['status'] ?? 'all';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        $period = $params['period'] ?? 'all';
        
        try {
            $Invoices_model = model("App\Models\Invoices_model");
            $invoices_table = $Invoices_model->db->prefixTable('invoices');
            
            $where = "WHERE $invoices_table.deleted = 0";
            
            // Add deadline filter
            if ($deadline_filter === 'after_today' || $deadline_filter === 'after today') {
                $where .= " AND $invoices_table.due_date >= CURDATE()";
            } elseif ($deadline_filter === 'before_today' || $deadline_filter === 'before today') {
                $where .= " AND $invoices_table.due_date < CURDATE()";
            }
            
            // Add status filter
            if ($status === 'paid' || $status === 'fully_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'";
            } elseif ($status === 'unpaid' || $status === 'not_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'";
            } elseif ($status === 'overdue') {
                $where .= " AND $invoices_table.status = 'not_paid' AND $invoices_table.due_date < CURDATE()";
            } elseif ($status === 'draft') {
                $where .= " AND $invoices_table.status = 'draft'";
            } elseif ($status === 'cancelled' || $status === 'failed') {
                $where .= " AND $invoices_table.status = 'cancelled'";
            }
            
            // Add period filter
            if ($period === 'this_month') {
                $where .= " AND DATE_FORMAT($invoices_table.invoice_date, '%Y-%m') = '" . date('Y-m') . "'";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR($invoices_table.invoice_date) = " . date('Y');
            }
            
            $limit_value = $limit ? intval($limit) : 100;
            $sql = "SELECT $invoices_table.id, $invoices_table.display_id, $invoices_table.invoice_value, $invoices_table.invoice_date, $invoices_table.due_date 
                    FROM $invoices_table 
                    $where 
                    ORDER BY $invoices_table.due_date ASC 
                    LIMIT $limit_value";
            
            $result = $Invoices_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No invoices found" : "No invoices found matching the criteria.";
            }
            
            $invoice_list = array();
            $invoice_number = 1;
            foreach ($result as $invoice) {
                if (!isset($invoice->id) || !$invoice->id) {
                    continue;
                }
                
                try {
                    $amount = function_exists('to_currency') ? to_currency($invoice->invoice_value ?? 0) : number_format($invoice->invoice_value ?? 0, 2);
                    $date = $invoice->invoice_date && $invoice->invoice_date !== '0000-00-00' ? date('d M, Y', strtotime($invoice->invoice_date)) : 'N/A';
                    $due_date = $invoice->due_date && $invoice->due_date !== '0000-00-00' ? date('d M, Y', strtotime($invoice->due_date)) : 'N/A';
                    $invoice_text = "{$invoice->display_id} - {$amount} - Due: {$due_date}";
                    
                    try {
                        $invoice_url = $this->get_page_url('invoices', array('view_id' => $invoice->id));
                    } catch (\Exception $e) {
                        $invoice_url = $this->get_page_url('invoices');
                    }
                    
                    $invoice_list[] = $invoice_number . ". " . $invoice_text . "\n" . $invoice_url;
                    $invoice_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            if (empty($invoice_list)) {
                return $return_raw ? "No invoices found" : "No invoices found matching the criteria.";
            }
            
            $formatted_list = implode("\n\n", $invoice_list);
            $count = count($invoice_list);
            
            if ($return_raw) {
                return "Invoice list by deadline ({$count} invoices):\n\n" . $formatted_list;
            }
            
            return "Here are the invoices:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting invoices by deadline: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get clients with invoices filtered by status and count limit
     */
    private function get_invoice_list_by_status_count($params, $return_raw = false) {
        $status = $params['status'] ?? 'paid';
        $limit = isset($params['limit']) ? intval($params['limit']) : 10;
        
        try {
            $Invoices_model = model("App\Models\Invoices_model");
            $Clients_model = model("App\Models\Clients_model");
            $invoices_table = $Invoices_model->db->prefixTable('invoices');
            $clients_table = $Clients_model->db->prefixTable('clients');
            
            $where = "WHERE $invoices_table.deleted = 0 AND $clients_table.deleted = 0";
            
            // Add status filter
            if ($status === 'paid' || $status === 'fully_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'"; // Will need payment check
            } elseif ($status === 'unpaid' || $status === 'not_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'";
            } elseif ($status === 'overdue') {
                $where .= " AND $invoices_table.status = 'not_paid' AND $invoices_table.due_date < CURDATE()";
            } elseif ($status === 'draft') {
                $where .= " AND $invoices_table.status = 'draft'";
            } elseif ($status === 'cancelled') {
                $where .= " AND $invoices_table.status = 'cancelled'";
            }
            
            $sql = "SELECT DISTINCT $clients_table.id, $clients_table.company_name, COUNT($invoices_table.id) as invoice_count
                    FROM $clients_table
                    INNER JOIN $invoices_table ON $invoices_table.client_id = $clients_table.id
                    $where
                    GROUP BY $clients_table.id, $clients_table.company_name
                    ORDER BY invoice_count DESC
                    LIMIT " . intval($limit);
            
            $result = $Clients_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No clients found" : "No clients found with invoices matching that status.";
            }
            
            $client_list = array();
            $client_number = 1;
            foreach ($result as $client) {
                try {
                    $client_text = "{$client->company_name} - {$client->invoice_count} invoice" . ($client->invoice_count != 1 ? 's' : '');
                    
                    try {
                        $client_url = $this->get_page_url('clients', array('view_id' => $client->id));
                    } catch (\Exception $e) {
                        $client_url = $this->get_page_url('clients');
                    }
                    
                    $client_list[] = $client_number . ". " . $client_text . "\n" . $client_url;
                    $client_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            $formatted_list = implode("\n\n", $client_list);
            $count = count($client_list);
            
            if ($return_raw) {
                return "Clients with {$status} invoices ({$count} clients):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} clients with {$status} invoices:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting clients by invoice status: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get total/sum of invoices filtered by status for all clients
     */
    private function get_invoice_total_by_status($params, $return_raw = false) {
        $status = $params['status'] ?? 'paid';
        $aggregation = $params['aggregation'] ?? 'sum';
        
        try {
            $Invoices_model = model("App\Models\Invoices_model");
            $invoices_table = $Invoices_model->db->prefixTable('invoices');
            
            $where = "WHERE $invoices_table.deleted = 0";
            
            // Add status filter
            if ($status === 'paid' || $status === 'fully_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'"; // Will need payment check
            } elseif ($status === 'unpaid' || $status === 'not_paid') {
                $where .= " AND $invoices_table.status = 'not_paid'";
            } elseif ($status === 'overdue') {
                $where .= " AND $invoices_table.status = 'not_paid' AND $invoices_table.due_date < CURDATE()";
            } elseif ($status === 'draft') {
                $where .= " AND $invoices_table.status = 'draft'";
            } elseif ($status === 'cancelled') {
                $where .= " AND $invoices_table.status = 'cancelled'";
            }
            
            $sql = "SELECT SUM($invoices_table.invoice_value) as total FROM $invoices_table $where";
            $result = $Invoices_model->db->query($sql)->getRow();
            $total = $result->total ?? 0;
            
            if ($return_raw) {
                return "Total {$status} invoices: " . to_currency($total);
            }
            
            return "Total amount of {$status} invoices is " . to_currency($total) . ".";
            
        } catch (Exception $e) {
            log_message('error', 'Error getting invoice total by status: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get leads filtered by source
     */
    private function get_lead_list_by_source($params, $return_raw = false) {
        $source = $params['source'] ?? '';
        if (empty($source)) {
            return $return_raw ? "No source specified" : "Please specify a source (google, facebook, twitter, youtube, other).";
        }
        
        try {
            $Clients_model = model("App\Models\Clients_model");
            $Lead_source_model = model("App\Models\Lead_source_model");
            $clients_table = $Clients_model->db->prefixTable('clients');
            $lead_source_table = $Clients_model->db->prefixTable('lead_source');
            
            // Find source ID
            $source_escaped = $Clients_model->db->escapeLikeString($source);
            $source_sql = "SELECT id, title FROM $lead_source_table WHERE LOWER(title) LIKE LOWER('%{$source_escaped}%') LIMIT 1";
            $source_result = $Clients_model->db->query($source_sql)->getRow();
            
            if (!$source_result) {
                return $return_raw ? "Source not found" : "I couldn't find a source named '{$source}'. Please check the spelling.";
            }
            
            $source_id = $source_result->id;
            
            $sql = "SELECT $clients_table.id, $clients_table.company_name 
                    FROM $clients_table 
                    WHERE $clients_table.deleted = 0 
                    AND $clients_table.is_lead = 1 
                    AND $clients_table.lead_source_id = $source_id
                    ORDER BY $clients_table.company_name ASC 
                    LIMIT 100";
            
            $result = $Clients_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No leads found" : "No leads found from source '{$source_result->title}'.";
            }
            
            $lead_list = array();
            $lead_number = 1;
            foreach ($result as $lead) {
                try {
                    $lead_text = $lead->company_name;
                    
                    try {
                        $lead_url = $this->get_page_url('leads', array('view_id' => $lead->id));
                    } catch (\Exception $e) {
                        $lead_url = $this->get_page_url('leads');
                    }
                    
                    $lead_list[] = $lead_number . ". " . $lead_text . "\n" . $lead_url;
                    $lead_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            $formatted_list = implode("\n\n", $lead_list);
            $count = count($lead_list);
            
            if ($return_raw) {
                return "Leads from {$source_result->title} ({$count} leads):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} leads from {$source_result->title}:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting leads by source: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get count of leads filtered by source
     */
    private function get_lead_count_by_source($params, $return_raw = false) {
        $source = $params['source'] ?? '';
        if (empty($source)) {
            return $return_raw ? "No source specified" : "Please specify a source (google, facebook, twitter, youtube, other).";
        }
        
        try {
            $Clients_model = model("App\Models\Clients_model");
            $clients_table = $Clients_model->db->prefixTable('clients');
            $lead_source_table = $Clients_model->db->prefixTable('lead_source');
            
            // Find source ID
            $source_escaped = $Clients_model->db->escapeLikeString($source);
            $source_sql = "SELECT id, title FROM $lead_source_table WHERE LOWER(title) LIKE LOWER('%{$source_escaped}%') LIMIT 1";
            $source_result = $Clients_model->db->query($source_sql)->getRow();
            
            if (!$source_result) {
                return $return_raw ? "Source not found" : "I couldn't find a source named '{$source}'.";
            }
            
            $source_id = $source_result->id;
            
            $sql = "SELECT COUNT(*) as total FROM $clients_table 
                    WHERE $clients_table.deleted = 0 
                    AND $clients_table.is_lead = 1 
                    AND $clients_table.lead_source_id = $source_id";
            
            $result = $Clients_model->db->query($sql)->getRow();
            $count = $result->total ?? 0;
            
            if ($return_raw) {
                return "Lead count from {$source_result->title}: {$count}";
            }
            
            return "You have {$count} lead" . ($count != 1 ? 's' : '') . " from {$source_result->title}.";
            
        } catch (Exception $e) {
            log_message('error', 'Error getting lead count by source: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get projects filtered by type (client_project/internal_project) with optional aggregation
     */
    private function get_project_list_by_type($params, $return_raw = false) {
        $project_type = $params['project_type'] ?? 'client_project';
        $aggregation = $params['aggregation'] ?? null;
        
        try {
            $Projects_model = model("App\Models\Projects_model");
            $projects_table = $Projects_model->db->prefixTable('projects');
            
            $where = "WHERE $projects_table.deleted = 0";
            
            // Filter by project type
            if ($project_type === 'client_project' || $project_type === 'client project') {
                $where .= " AND $projects_table.project_type = 'client_project'";
            } elseif ($project_type === 'internal_project' || $project_type === 'internal project') {
                $where .= " AND $projects_table.project_type = 'internal_project'";
            }
            
            // If aggregation is requested (sum of prices)
            if ($aggregation === 'sum' || $aggregation === 'total' || $aggregation === 'plus' || $aggregation === 'add') {
                $sql = "SELECT SUM($projects_table.price) as total FROM $projects_table $where";
                $result = $Projects_model->db->query($sql)->getRow();
                $total = $result->total ?? 0;
                
                if ($return_raw) {
                    return "Total price of {$project_type} projects: " . to_currency($total);
                }
                
                return "Total price of {$project_type} projects is " . to_currency($total) . ".";
            }
            
            // Otherwise return list of titles/names
            $sql = "SELECT $projects_table.id, $projects_table.title 
                    FROM $projects_table 
                    $where 
                    ORDER BY $projects_table.title ASC 
                    LIMIT 100";
            
            $result = $Projects_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No projects found" : "No {$project_type} projects found.";
            }
            
            $project_list = array();
            $project_number = 1;
            foreach ($result as $project) {
                try {
                    try {
                        $project_url = $this->get_page_url('projects', array('view_id' => $project->id));
                    } catch (\Exception $e) {
                        $project_url = $this->get_page_url('projects');
                    }
                    
                    $project_list[] = $project_number . ". " . $project->title . "\n" . $project_url;
                    $project_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            $formatted_list = implode("\n\n", $project_list);
            $count = count($project_list);
            
            if ($return_raw) {
                return "{$project_type} projects ({$count} projects):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} {$project_type} projects:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting projects by type: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get projects filtered by status
     */
    private function get_project_list_by_status($params, $return_raw = false) {
        $status = $params['status'] ?? 'open';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        
        // Use existing project_list method with status parameter
        return $this->get_project_list($status, $return_raw, $limit);
    }
    
    /**
     * Get projects filtered by assigned team member
     */
    private function get_project_list_by_assigned($params, $return_raw = false) {
        $assigned_to = $params['assigned_to'] ?? '';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        
        if (empty($assigned_to)) {
            return $return_raw ? "No team member name provided" : "Please specify a team member name.";
        }
        
        try {
            $Projects_model = model("App\Models\Projects_model");
            $Users_model = model("App\Models\Users_model");
            $projects_table = $Projects_model->db->prefixTable('projects');
            $users_table = $Users_model->db->prefixTable('users');
            
            // Find user ID by name
            $assigned_name_escaped = $Users_model->db->escapeLikeString($assigned_to);
            $user_sql = "SELECT id FROM $users_table WHERE deleted = 0 AND (LOWER(CONCAT(first_name, ' ', last_name)) LIKE LOWER('%{$assigned_name_escaped}%') OR LOWER(first_name) LIKE LOWER('%{$assigned_name_escaped}%') OR LOWER(last_name) LIKE LOWER('%{$assigned_name_escaped}%')) LIMIT 1";
            $user_result = $Users_model->db->query($user_sql)->getRow();
            
            if (!$user_result) {
                return $return_raw ? "Team member not found" : "I couldn't find a team member named '{$assigned_to}'.";
            }
            
            $user_id = $user_result->id;
            $limit_value = $limit ? intval($limit) : 100;
            
            $sql = "SELECT $projects_table.id, $projects_table.title 
                    FROM $projects_table 
                    WHERE $projects_table.deleted = 0 
                    AND FIND_IN_SET($user_id, $projects_table.members) > 0
                    ORDER BY $projects_table.title ASC 
                    LIMIT $limit_value";
            
            $result = $Projects_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No projects found" : "No projects found assigned to '{$assigned_to}'.";
            }
            
            $project_list = array();
            $project_number = 1;
            foreach ($result as $project) {
                try {
                    try {
                        $project_url = $this->get_page_url('projects', array('view_id' => $project->id));
                    } catch (\Exception $e) {
                        $project_url = $this->get_page_url('projects');
                    }
                    
                    $project_list[] = $project_number . ". " . $project->title . "\n" . $project_url;
                    $project_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            $formatted_list = implode("\n\n", $project_list);
            $count = count($project_list);
            
            if ($return_raw) {
                return "Projects assigned to {$assigned_to} ({$count} projects):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} projects assigned to {$assigned_to}:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting projects by assigned: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get projects filtered by deadline
     */
    private function get_project_list_by_deadline($params, $return_raw = false) {
        $deadline_filter = $params['deadline_filter'] ?? 'after_today';
        $status = $params['status'] ?? 'all';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        
        try {
            $Projects_model = model("App\Models\Projects_model");
            $projects_table = $Projects_model->db->prefixTable('projects');
            
            $where = "WHERE $projects_table.deleted = 0";
            
            // Add deadline filter
            if ($deadline_filter === 'after_today' || $deadline_filter === 'after today') {
                $where .= " AND $projects_table.deadline >= CURDATE()";
            } elseif ($deadline_filter === 'before_today' || $deadline_filter === 'before today') {
                $where .= " AND $projects_table.deadline < CURDATE()";
            }
            
            // Add status filter
            if ($status === 'open') {
                $where .= " AND $projects_table.status_id = 1";
            } elseif ($status === 'completed') {
                $where .= " AND $projects_table.status_id = 2";
            } elseif ($status === 'hold') {
                $where .= " AND $projects_table.status_id = 3";
            } elseif ($status === 'cancelled') {
                $where .= " AND $projects_table.status_id = 4";
            }
            
            $limit_value = $limit ? intval($limit) : 100;
            $sql = "SELECT $projects_table.id, $projects_table.title, $projects_table.deadline 
                    FROM $projects_table 
                    $where 
                    ORDER BY $projects_table.deadline ASC 
                    LIMIT $limit_value";
            
            $result = $Projects_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No projects found" : "No projects found matching the criteria.";
            }
            
            $project_list = array();
            $project_number = 1;
            foreach ($result as $project) {
                try {
                    $deadline_text = $project->deadline && $project->deadline !== '0000-00-00' ? date('d M, Y', strtotime($project->deadline)) : 'No deadline';
                    $project_text = "{$project->title} - Deadline: {$deadline_text}";
                    
                    try {
                        $project_url = $this->get_page_url('projects', array('view_id' => $project->id));
                    } catch (\Exception $e) {
                        $project_url = $this->get_page_url('projects');
                    }
                    
                    $project_list[] = $project_number . ". " . $project_text . "\n" . $project_url;
                    $project_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            $formatted_list = implode("\n\n", $project_list);
            $count = count($project_list);
            
            if ($return_raw) {
                return "Projects by deadline ({$count} projects):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} projects:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting projects by deadline: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get clients filtered by assigned team member
     */
    private function get_client_list_by_assigned($params, $return_raw = false) {
        $assigned_to = $params['assigned_to'] ?? '';
        $limit = isset($params['limit']) ? intval($params['limit']) : null;
        
        if (empty($assigned_to)) {
            return $return_raw ? "No team member name provided" : "Please specify a team member name.";
        }
        
        try {
            $Clients_model = model("App\Models\Clients_model");
            $Users_model = model("App\Models\Users_model");
            $clients_table = $Clients_model->db->prefixTable('clients');
            $users_table = $Users_model->db->prefixTable('users');
            
            // Find user ID by name
            $assigned_name_escaped = $Users_model->db->escapeLikeString($assigned_to);
            $user_sql = "SELECT id FROM $users_table WHERE deleted = 0 AND (LOWER(CONCAT(first_name, ' ', last_name)) LIKE LOWER('%{$assigned_name_escaped}%') OR LOWER(first_name) LIKE LOWER('%{$assigned_name_escaped}%') OR LOWER(last_name) LIKE LOWER('%{$assigned_name_escaped}%')) LIMIT 1";
            $user_result = $Users_model->db->query($user_sql)->getRow();
            
            if (!$user_result) {
                return $return_raw ? "Team member not found" : "I couldn't find a team member named '{$assigned_to}'.";
            }
            
            $user_id = $user_result->id;
            $limit_value = $limit ? intval($limit) : 100;
            
            $sql = "SELECT $clients_table.id, $clients_table.company_name 
                    FROM $clients_table 
                    WHERE $clients_table.deleted = 0 
                    AND $clients_table.owner_id = $user_id
                    ORDER BY $clients_table.company_name ASC 
                    LIMIT $limit_value";
            
            $result = $Clients_model->db->query($sql)->getResult();
            
            if (empty($result)) {
                return $return_raw ? "No clients found" : "No clients found assigned to '{$assigned_to}'.";
            }
            
            $client_list = array();
            $client_number = 1;
            foreach ($result as $client) {
                try {
                    try {
                        $client_url = $this->get_page_url('clients', array('view_id' => $client->id));
                    } catch (\Exception $e) {
                        $client_url = $this->get_page_url('clients');
                    }
                    
                    $client_list[] = $client_number . ". " . $client->company_name . "\n" . $client_url;
                    $client_number++;
                } catch (\Exception $e) {
                    continue;
                }
            }
            
            $formatted_list = implode("\n\n", $client_list);
            $count = count($client_list);
            
            if ($return_raw) {
                return "Clients assigned to {$assigned_to} ({$count} clients):\n\n" . $formatted_list;
            }
            
            return "Here are {$count} clients assigned to {$assigned_to}:\n\n" . $formatted_list;
            
        } catch (Exception $e) {
            log_message('error', 'Error getting clients by assigned: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Track query start
     */
    private function track_query_start($message) {
        if (!$this->query_tracker_enabled) return null;
        
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                error_log('Database connection failed in track_query_start');
                return null;
            }
            $user_id = isset($this->login_user) && isset($this->login_user->id) ? $this->login_user->id : null;
            $query_hash = md5(strtolower(trim($message)));
            $voice_or_text = isset($_POST['voice']) ? 'voice' : 'text';
            
            $data = [
                'user_id' => $user_id,
                'query_text' => $message,
                'query_hash' => $query_hash,
                'voice_or_text' => $voice_or_text,
                'timestamp' => date('Y-m-d H:i:s')
            ];
            
            $db->table('rise_chatbot_queries')->insert($data);
            return $db->insertID();
        } catch (\Exception $e) {
            error_log('Query tracking error: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Track query end
     */
    private function track_query_end($query_id, $response, $response_time, $method_used, $success) {
        if (!$this->query_tracker_enabled || !$query_id) return;
        
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                error_log('Database connection failed in track_query_end');
                return;
            }
            
            // Update query record
            $update_data = [
                'response_time_ms' => round($response_time),
                'success' => $success ? 1 : 0
            ];
            
            if ($method_used) {
                $update_data['method_used'] = $method_used;
            }
            
            $db->table('rise_chatbot_queries')
                ->where('id', $query_id)
                ->update($update_data);
            
            // Store response
            $response_hash = md5($response);
            $db->table('rise_chatbot_responses')->insert([
                'query_id' => $query_id,
                'response_text' => $response,
                'response_hash' => $response_hash
            ]);
            
            // Update performance metrics
            $module = $this->current_method_used === 'dynamic_sql' ? 'dynamic' : ($this->current_method_used ?? 'unknown');
            $this->update_performance_metrics($module, $success, $response_time);
            
        } catch (\Exception $e) {
            error_log('Query tracking end error: ' . $e->getMessage());
        }
    }
    
    /**
     * Update performance metrics
     */
    private function update_performance_metrics($module, $success, $response_time) {
        try {
            $db = \Config\Database::connect();
            $today = date('Y-m-d');
            
            // Get or create today's record
            $record = $db->table('rise_chatbot_performance')
                ->where('date', $today)
                ->where('module', $module)
                ->get()
                ->getRowArray();
            
            if ($record) {
                // Update existing
                $new_total = $record['total_queries'] + 1;
                $new_success = $record['success_count'] + ($success ? 1 : 0);
                $new_failure = $record['failure_count'] + ($success ? 0 : 1);
                $new_avg_time = (($record['avg_response_time'] * $record['total_queries']) + $response_time) / $new_total;
                
                $db->table('rise_chatbot_performance')
                    ->where('id', $record['id'])
                    ->update([
                        'total_queries' => $new_total,
                        'success_count' => $new_success,
                        'failure_count' => $new_failure,
                        'avg_response_time' => round($new_avg_time, 2)
                    ]);
            } else {
                // Create new
                $db->table('rise_chatbot_performance')->insert([
                    'date' => $today,
                    'module' => $module,
                    'total_queries' => 1,
                    'success_count' => $success ? 1 : 0,
                    'failure_count' => $success ? 0 : 1,
                    'avg_response_time' => round($response_time, 2)
                ]);
            }
        } catch (\Exception $e) {
            error_log('Performance metrics error: ' . $e->getMessage());
        }
    }
    
    /**
     * Get cached response
     */
    private function get_cached_response($message) {
        if (!$this->cache_enabled) return null;
        
        try {
            $db = \Config\Database::connect();
            $query_hash = md5(strtolower(trim($message)));
            
            $cache = $db->table('rise_chatbot_cache')
                ->where('query_hash', $query_hash)
                ->where('expires_at >', date('Y-m-d H:i:s'))
                ->get()
                ->getRowArray();
            
            if ($cache) {
                // Update hit count and last_used
                $db->table('rise_chatbot_cache')
                    ->where('id', $cache['id'])
                    ->update([
                        'hit_count' => $cache['hit_count'] + 1,
                        'last_used' => date('Y-m-d H:i:s')
                    ]);
                
                return $cache['response_text'];
            }
            
            return null;
        } catch (\Exception $e) {
            error_log('Cache get error: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Store in cache
     */
    private function store_cache($message, $response, $sql, $module) {
        if (!$this->cache_enabled) return;
        
        try {
            $db = \Config\Database::connect();
            $query_hash = md5(strtolower(trim($message)));
            
            // Cache for 1 hour for data queries, 5 minutes for counts
            $cache_ttl_data = $this->groq_config['cache_ttl_data'] ?? 3600; // 1 hour
            $cache_ttl_count = $this->groq_config['cache_ttl_count'] ?? 300; // 5 minutes
            
            $expires_at = date('Y-m-d H:i:s', time() + $cache_ttl_data);
            if (stripos($message, 'count') !== false || stripos($message, 'how many') !== false) {
                $expires_at = date('Y-m-d H:i:s', time() + $cache_ttl_count);
            }
            
            $data = [
                'query_hash' => $query_hash,
                'response_text' => $response,
                'sql_used' => $sql,
                'module' => $module,
                'expires_at' => $expires_at,
                'created_at' => date('Y-m-d H:i:s'),
                'last_used' => date('Y-m-d H:i:s'),
                'hit_count' => 1
            ];
            
            // Insert or update
            $existing = $db->table('rise_chatbot_cache')
                ->where('query_hash', $query_hash)
                ->get()
                ->getRowArray();
            
            if ($existing) {
                $db->table('rise_chatbot_cache')
                    ->where('id', $existing['id'])
                    ->update($data);
            } else {
                $db->table('rise_chatbot_cache')->insert($data);
            }
        } catch (\Exception $e) {
            error_log('Cache store error: ' . $e->getMessage());
        }
    }
    
    /**
     * Handle user feedback
     */
    function submit_feedback() {
        header('Content-Type: application/json');
        
        try {
            $query_id = $this->request->getPost('query_id');
            $rating = $this->request->getPost('rating'); // 1-5 or thumbs up/down
            $was_helpful = $this->request->getPost('was_helpful');
            $correction_text = $this->request->getPost('correction_text');
            
            if (!$query_id) {
                echo json_encode(['success' => false, 'error' => 'Query ID required']);
                exit();
            }
            
            $user_id = isset($this->login_user) && isset($this->login_user->id) ? $this->login_user->id : null;
            
            $db = \Config\Database::connect();
            $db->table('rise_chatbot_feedback')->insert([
                'query_id' => $query_id,
                'user_id' => $user_id,
                'rating' => $rating,
                'was_helpful' => $was_helpful ? 1 : 0,
                'correction_text' => $correction_text,
                'timestamp' => date('Y-m-d H:i:s')
            ]);
            
            echo json_encode(['success' => true, 'message' => 'Feedback submitted']);
            
            // Trigger pattern learning from feedback
            $this->learn_from_feedback($query_id);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }
    
    /**
     * Match query to learned patterns
     */
    private function match_learned_pattern($message) {
        try {
            $db = \Config\Database::connect();
            $message_lower = strtolower(trim($message));
            
            error_log('Pattern Matching: Query = ' . substr($message, 0, 50));
            
            // Get all active patterns ordered by success rate and usage
            // Lower threshold to 0 (allow all patterns) - patterns will improve over time
            $patterns = $db->table('rise_chatbot_patterns')
                ->where('success_rate >=', 0) // Allow all patterns (new patterns start at 100%)
                ->orderBy('success_rate', 'DESC')
                ->orderBy('usage_count', 'DESC')
                ->get()
                ->getResultArray();
            
            error_log('Pattern Matching: Found ' . count($patterns) . ' patterns in database');
            
            if (empty($patterns)) {
                error_log('Pattern Matching: No patterns found in database!');
                return null;
            }
            
            // Log first few patterns for debugging
            foreach (array_slice($patterns, 0, 5) as $idx => $p) {
                error_log('Pattern ' . ($idx + 1) . ': ' . $p['pattern_text'] . ' (rate: ' . $p['success_rate'] . ', usage: ' . $p['usage_count'] . ')');
            }
            
            // Extract status FIRST - if status found, don't extract client name (status queries don't need client)
            $extracted_status = $this->extract_status($message);
            
            // Extract client name ONLY if no status found (status queries don't need client names)
            $extracted_client_name = null;
            if (empty($extracted_status)) {
                $extracted_client_name = $this->extract_client_name($message);
            } else {
                error_log('Pattern Matching: Status found (' . $extracted_status . '), skipping client name extraction');
            }
            $has_client_name = !empty($extracted_client_name);
            
            // Also check if query contains "client" word
            $query_has_client_word = preg_match('/\bclient\b/i', $message);
            
            error_log('Pattern Matching: Extracted status = ' . ($extracted_status ?: 'NONE'));
            error_log('Pattern Matching: Extracted client name = ' . ($extracted_client_name ?: 'NONE'));
            error_log('Pattern Matching: Query has client name = ' . ($has_client_name ? 'YES' : 'NO'));
            error_log('Pattern Matching: Query has "client" word = ' . ($query_has_client_word ? 'YES' : 'NO'));
            
            // Sort patterns by specificity: prioritize client-specific patterns if query has client name
            if ($has_client_name) {
                usort($patterns, function($a, $b) {
                    $a_has_client_param = strpos($a['pattern_text'], '{client_name}') !== false;
                    $b_has_client_param = strpos($b['pattern_text'], '{client_name}') !== false;
                    $a_has_client_word = strpos(strtolower($a['pattern_text']), 'client') !== false;
                    $b_has_client_word = strpos(strtolower($b['pattern_text']), 'client') !== false;
                    
                    // Patterns with {client_name} parameter get highest priority
                    if ($a_has_client_param && !$b_has_client_param) return -1;
                    if (!$a_has_client_param && $b_has_client_param) return 1;
                    
                    // Then patterns with "client" word
                    if ($a_has_client_word && !$b_has_client_word) return -1;
                    if (!$a_has_client_word && $b_has_client_word) return 1;
                    
                    return 0; // keep original order
                });
                error_log('Pattern Matching: Sorted patterns - client-specific patterns prioritized');
            } elseif ($query_has_client_word) {
                // If query has "client" word but no client name extracted, still prioritize client patterns
                usort($patterns, function($a, $b) {
                    $a_has_client = strpos(strtolower($a['pattern_text']), 'client') !== false;
                    $b_has_client = strpos(strtolower($b['pattern_text']), 'client') !== false;
                    
                    if ($a_has_client && !$b_has_client) return -1;
                    if (!$a_has_client && $b_has_client) return 1;
                    return 0;
                });
                error_log('Pattern Matching: Sorted patterns - patterns with "client" word prioritized');
            }
            
            // Try to match query to patterns
            $pattern_index = 0;
            foreach ($patterns as $pattern) {
                $pattern_index++;
                error_log('Pattern Matching: Checking pattern #' . $pattern_index . ': ' . $pattern['pattern_text']);
                $pattern_text = strtolower($pattern['pattern_text']);
                $sql_template = $pattern['sql_template'];
                $module = $pattern['module'] ?? 'unknown';
                
                // Check if pattern requires client name or status
                $pattern_requires_client = strpos($pattern_text, '{client_name}') !== false;
                $pattern_requires_status = strpos($pattern_text, '{status}') !== false;
                
                // FIXED: Only skip if pattern REQUIRES client but query doesn't have it
                // If query has client but pattern doesn't require it, still try to match (pattern might work without client)
                if (!$has_client_name && $pattern_requires_client) {
                    error_log('Pattern Matching: Skipping - Pattern requires client but query doesn\'t have it');
                    continue; // Pattern requires client name but query doesn't have it
                }
                
                // FIXED: Only skip if pattern REQUIRES status but query doesn't have it
                if (!$extracted_status && $pattern_requires_status) {
                    error_log('Pattern Matching: Skipping - Pattern requires status but query doesn\'t have it');
                    continue; // Pattern requires status but query doesn't have it
                }
                
                // If query has client name but pattern doesn't require it, still try to match (might be a generic pattern that can work)
                
                error_log('Pattern Matching: Pattern requires client = ' . ($pattern_requires_client ? 'YES' : 'NO') . ', proceeding with match...');
                
                // Synonym mapping for better matching
                $synonyms = [
                    'price' => ['cost', 'budget', 'amount', 'value', 'quoted', 'quotation'],
                    'cost' => ['price', 'budget', 'amount', 'value'],
                    'budget' => ['price', 'cost', 'amount', 'value'],
                    'amount' => ['price', 'cost', 'budget', 'value'],
                    'how many' => ['count', 'total', 'number of', 'quantity'],
                    'count' => ['how many', 'total', 'number of'],
                    'total' => ['sum', 'all', 'overall', 'cumulative'],
                    'sum' => ['total', 'all', 'overall'],
                    'average' => ['avg', 'mean'],
                    'project' => ['projects'],
                    'invoice' => ['invoices', 'billing'],
                    'client' => ['clients', 'customer', 'customers'],
                    'paid' => ['fully paid', 'payment received'],
                    'unpaid' => ['not paid', 'pending payment'],
                    'overdue' => ['past due', 'late payment'],
                    'completed' => ['finished', 'done', 'closed'],
                    'active' => ['ongoing', 'in progress', 'current'],
                    'hold' => ['on hold', 'paused', 'suspended'],
                    'open' => ['active', 'ongoing'],
                    'closed' => ['completed', 'finished'],
                ];
                
                // Normalize words for better matching (handle plurals, variations, synonyms)
                $normalize_word = function($word) use ($synonyms) {
                    $word_lower = strtolower(trim($word));
                    // Remove common endings
                    $word_lower = rtrim($word_lower, 's'); // Remove plural 's'
                    $word_lower = rtrim($word_lower, '?'); // Remove question mark
                    $word_lower = rtrim($word_lower, '.'); // Remove period
                    $word_lower = rtrim($word_lower, ','); // Remove comma
                    
                    // Check synonyms
                    foreach ($synonyms as $key => $synonym_list) {
                        if ($word_lower === $key || in_array($word_lower, $synonym_list)) {
                            return $key; // Return canonical form
                        }
                    }
                    
                    return $word_lower;
                };
                
                // Extract key words from pattern (ignore placeholders and common words)
                // Note: Keep "has", "we", "have" for patterns like "how many project {client_name} has" or "how many projects we have for {client_name}"
                // Also keep "for" if pattern has {client_name} (it's important for matching)
                $pattern_words = array_filter(explode(' ', $pattern_text), function($w) use ($pattern_requires_client) {
                    $w = trim($w);
                    // Keep "for" if pattern requires client (it's part of the structure)
                    $keep_for = $pattern_requires_client && $w === 'for';
                    return strlen($w) > 1 && 
                           $w !== '{client_name}' && 
                           $w !== '{status}' && 
                           $w !== '{number}' &&
                           ($keep_for || !in_array($w, ['for', 'of', 'the', 'a', 'an', 'in', 'on', 'at', 'to']));
                });
                
                error_log('Pattern Matching: Pattern words: ' . implode(', ', $pattern_words));
                
                // Extract key words from query - remove quoted text first
                $message_for_matching = $message_lower;
                // Remove quoted client names for word matching (they're handled separately)
                // But keep the structure - replace with placeholder to maintain word count
                $message_for_matching = preg_replace('/["\'][^"\']+["\']/', '{client_placeholder}', $message_for_matching);
                
                // Extract key words from query
                // Note: Keep "has", "we", "have" for queries like "how many projects X has" or "how many projects we have for X"
                // Also keep important words like "total", "amount", "sum" even if they're common
                // Keep "for" if we have client placeholder (it's part of the structure)
                $query_words_raw = explode(' ', $message_for_matching);
                $has_client_placeholder = strpos($message_for_matching, '{client_placeholder}') !== false;
                $query_words = array_filter($query_words_raw, function($w) use ($has_client_name, $has_client_placeholder) {
                    $w = trim($w, '?.,\'"');
                    // Keep "for" if query has client (it's part of the structure)
                    $keep_for = ($has_client_name || $has_client_placeholder) && $w === 'for';
                    // Keep important calculation words and structure words
                    $important_words = ['total', 'sum', 'amount', 'average', 'avg', 'count', 'how', 'many', 'we', 'have', 'for', 'of', 'do'];
                    // Remove client placeholder from word list (it's not a real word)
                    if ($w === '{client_placeholder}') {
                        return false;
                    }
                    return strlen($w) > 1 && 
                           ($keep_for || !in_array($w, ['for', 'of', 'the', 'a', 'an', 'in', 'on', 'at', 'to']) || in_array($w, $important_words));
                });
                
                error_log('Pattern Matching: Query words: ' . implode(', ', $query_words));
                
                // Normalize and match words
                $match_score = 0;
                $total_pattern_words = count($pattern_words);
                
                foreach ($pattern_words as $pword) {
                    $pword_trimmed = trim($pword);
                    $pword_normalized = $normalize_word($pword_trimmed);
                    $matched = false;
                    
                    foreach ($query_words as $qword) {
                        $qword_clean = trim($qword, '?.,\'"');
                        $qword_normalized = $normalize_word($qword_clean);
                        
                        // Exact match
                        if ($pword_trimmed === $qword_clean) {
                            $match_score++;
                            $matched = true;
                            error_log("Pattern Matching: Exact match - '$pword_trimmed' = '$qword_clean'");
                            break;
                        }
                        
                        // Normalized match (handles plurals)
                        if ($pword_normalized === $qword_normalized) {
                            $match_score++;
                            $matched = true;
                            error_log("Pattern Matching: Normalized match - '$pword_trimmed' = '$qword_clean'");
                            break;
                        }
                        
                        // Synonym match (both normalized to same canonical form)
                        if ($pword_normalized !== $pword_trimmed || $qword_normalized !== $qword_clean) {
                            // Already normalized, check if they match
                            if ($pword_normalized === $qword_normalized) {
                                $match_score++;
                                $matched = true;
                                error_log("Pattern Matching: Synonym match - '$pword_trimmed' = '$qword_clean'");
                                break;
                            }
                        }
                        
                        // Partial match (fuzzy) - for longer words
                        if (strlen($pword_normalized) > 4 && strlen($qword_normalized) > 4) {
                            $similarity = 0;
                            similar_text($pword_normalized, $qword_normalized, $similarity);
                            if ($similarity > 80) { // 80% similarity
                                $match_score += 0.5; // Partial credit
                                $matched = true;
                                error_log("Pattern Matching: Fuzzy match (${similarity}%) - '$pword_trimmed' ≈ '$qword_clean'");
                                break;
                            }
                        }
                    }
                    
                    if (!$matched) {
                        error_log("Pattern Matching: No match for pattern word '$pword_trimmed'");
                    }
                }
                
                // Calculate match ratio
                $match_ratio = $total_pattern_words > 0 ? ($match_score / $total_pattern_words) : 0;
                
                // Bonus score for more specific patterns
                $specificity_bonus = 0;
                if ($has_client_name && strpos($pattern_text, 'client') !== false) {
                    $specificity_bonus = 0.2; // Prefer patterns that explicitly mention "client"
                }
                if (strpos($pattern_text, '{client_name}') !== false && $has_client_name) {
                    $specificity_bonus += 0.15; // Higher bonus for patterns with client_name parameter
                }
                
                // Lower threshold for client-specific queries (40% instead of 60%)
                // Also lower threshold if pattern has fewer words (more specific patterns)
                // FIXED: Also lower threshold for status-based queries
                $has_status = !empty($extracted_status);
                $pattern_requires_status = strpos($pattern_text, '{status}') !== false;
                
                $base_threshold = 0.6; // Default
                if ($has_client_name && $pattern_requires_client) {
                    $base_threshold = 0.4; // Client-specific queries
                } elseif ($has_status && $pattern_requires_status) {
                    $base_threshold = 0.4; // Status-based queries
                } elseif (($has_client_name || $has_status) && $total_pattern_words <= 5) {
                    $base_threshold = 0.5; // Short patterns with parameters
                }
                
                // If pattern has 5 or fewer words, lower threshold by 10%
                if ($total_pattern_words <= 5) {
                    $threshold = max(0.3, $base_threshold - 0.1);
                } else {
                    $threshold = $base_threshold;
                }
                
                $final_score = $match_ratio + $specificity_bonus;
                error_log('Pattern Matching: Match score = ' . $match_score . '/' . $total_pattern_words . ' = ' . round($match_ratio * 100, 2) . '%, Specificity bonus = ' . round($specificity_bonus * 100, 2) . '%, Final = ' . round($final_score * 100, 2) . '%, Threshold = ' . round($threshold * 100, 2) . '%');
                
                if ($total_pattern_words > 0 && $final_score >= $threshold) {
                    error_log('Pattern Matching: Match threshold met! Filling template...');
                    // Extract parameters from query (client names, status, etc.)
                    // Pass extracted client name to template filling for better accuracy
                    $sql = $this->fill_pattern_template($sql_template, $message, $pattern, $extracted_client_name);
                    
                    if ($sql) {
                        error_log('Pattern Matching: ✓ SUCCESS - Pattern matched: ' . $pattern_text);
                        error_log('Pattern Matching: Final SQL: ' . substr($sql, 0, 200));
                        return [
                            'pattern_id' => $pattern['id'],
                            'sql' => $sql,
                            'module' => $module,
                            'pattern_text' => $pattern['pattern_text'],
                            'confidence' => $match_ratio
                        ];
                    } else {
                        error_log('Pattern Matching: ✗ Template filling failed - SQL still has placeholders or extraction failed');
                        // Continue to next pattern instead of returning null immediately
                    }
                } else {
                    error_log('Pattern Matching: Match threshold not met (need 60%, got ' . round($match_ratio * 100, 2) . '%)');
                }
            }
            
            error_log('Pattern Matching: No pattern matched after checking all patterns');
            
            return null;
        } catch (\Exception $e) {
            error_log('Pattern matching exception: ' . $e->getMessage());
            error_log('Pattern matching exception trace: ' . $e->getTraceAsString());
            return null;
        } catch (\Error $e) {
            error_log('Pattern matching fatal error: ' . $e->getMessage());
            error_log('Pattern matching fatal error file: ' . $e->getFile() . ' line: ' . $e->getLine());
            error_log('Pattern matching fatal error trace: ' . $e->getTraceAsString());
            return null;
        }
    }
    
    /**
     * Fill pattern template with actual values from query
     * Enhanced to extract: client names, project names, amounts, status, dates, numbers
     * @param string $sql_template SQL template with placeholders
     * @param string $message Original user message
     * @param array $pattern Pattern array from database
     * @param string|null $pre_extracted_client_name Client name already extracted (optional)
     */
    private function fill_pattern_template($sql_template, $message, $pattern, $pre_extracted_client_name = null) {
        try {
            $sql = $sql_template;
            $message_lower = strtolower($message);
            $message_original = $message; // Keep original for better extraction
            
            error_log('Filling pattern template for: ' . substr($message, 0, 50));
            error_log('SQL template: ' . substr($sql_template, 0, 100));
            
            // Use pre-extracted client name if available, otherwise extract now
            $client_name = $pre_extracted_client_name ?: $this->extract_client_name($message);
            
            // Clean up client name: remove leading "for" and common words
            if ($client_name) {
                $client_name = preg_replace('/^for\s+/i', '', $client_name);
                $client_name = preg_replace('/\b(client|Client|total|amount|money|paid|invoices?|invocies?|all)\b/i', '', $client_name);
                $client_name = trim($client_name);
            }
            
            // Extract project name
            $project_name = $this->extract_project_name($message);
            
            // Extract amounts (with comma support: 50,000, 100k, etc.)
            $amounts = $this->extract_amounts($message);
            
            // Extract status
            $status = $this->extract_status($message);
            
            // Extract numbers (days, counts, limits)
            $numbers = $this->extract_numbers($message);
            
            // Extract date range for date-based queries
            $date_range = $this->extract_date_range($message);
            
            // Replace client_name placeholder
            if ($client_name) {
                error_log('Replacing {client_name} with: ' . $client_name);
                // Clean client name (remove extra spaces, trim, remove null bytes and control characters)
                $client_name_clean = trim($client_name);
                // Remove null bytes and control characters that can break SQL
                $client_name_clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $client_name_clean);
                // Remove non-breaking spaces and other Unicode whitespace
                $client_name_clean = preg_replace('/[\xC2\xA0\xE2\x80\x8B]/u', ' ', $client_name_clean);
                // Normalize multiple spaces to single space
                $client_name_clean = preg_replace('/\s+/', ' ', $client_name_clean);
                $client_name_clean = trim($client_name_clean);
                // Escape single quotes for SQL (replace ' with '')
                $client_name_escaped = str_replace("'", "''", $client_name_clean);
                // Also escape backslashes for SQL
                $client_name_escaped = str_replace("\\", "\\\\", $client_name_escaped);
                
                // Replace in various SQL formats - ORDER MATTERS! Replace longer patterns first
                // First replace patterns with quotes and LIKE - use preg_replace for safety
                $sql = preg_replace("/LOWER\('%\{client_name\}%'\)/", "LOWER('%" . $client_name_escaped . "%')", $sql);
                $sql = preg_replace('/LOWER\("%\{client_name\}%"\)/', "LOWER(\"%" . $client_name_escaped . "%\")", $sql);
                $sql = preg_replace("/'%\{client_name\}%'/", "'%" . $client_name_escaped . "%'", $sql);
                $sql = preg_replace('/"%\{client_name\}%"/', '"%' . $client_name_escaped . '%"', $sql);
                // Then replace patterns with just placeholder
                $sql = str_replace('%{client_name}%', '%' . $client_name_escaped . '%', $sql);
                $sql = str_replace('{client_name}', $client_name_escaped, $sql);
                
                // Final validation: ensure no unescaped single quotes in LIKE clause
                // Check if SQL has proper closing quotes
                if (preg_match("/LIKE\s+'%[^']*$/", $sql)) {
                    error_log('ERROR: SQL LIKE clause missing closing quote!');
                    error_log('SQL: ' . substr($sql, 0, 300));
                    error_log('Client name was: ' . $client_name);
                    error_log('Escaped client name was: ' . $client_name_escaped);
                    return null;
                }
                
                // Validate SQL after replacement (check for balanced quotes)
                // Count single quotes (excluding escaped quotes '')
                $sql_for_count = str_replace("''", "", $sql);
                $single_quotes = substr_count($sql_for_count, "'");
                if ($single_quotes % 2 !== 0) {
                    error_log('ERROR: SQL has unbalanced single quotes after client_name replacement!');
                    error_log('SQL: ' . substr($sql, 0, 300));
                    error_log('Client name was: ' . $client_name);
                    error_log('Escaped client name was: ' . $client_name_escaped);
                    return null;
                }
                
                error_log('SQL after client_name replacement: ' . substr($sql, 0, 200));
            } else {
                // If pattern requires client_name but we couldn't extract it, log warning
                if (strpos($sql_template, '{client_name}') !== false) {
                    error_log('WARNING: Pattern requires client_name but extraction failed!');
                    error_log('Message was: ' . substr($message, 0, 100));
                }
            }
            
            // Replace project_name placeholder
            if ($project_name) {
                error_log('Replacing {project_name} with: ' . $project_name);
                $sql = str_replace("LOWER('%{project_name}%')", "LOWER('%" . $project_name . "%')", $sql);
                $sql = str_replace("'%{project_name}%'", "'%" . $project_name . "%'", $sql);
                $sql = str_replace('{project_name}', $project_name, $sql);
                $sql = str_replace('%{project_name}%', '%' . $project_name . '%', $sql);
            }
            
            // Replace status placeholder
            if ($status) {
                error_log('Replacing {status} with: ' . $status);
                $status_lower = strtolower($status);
                
                // Replace in various SQL formats
                $sql = str_replace("'%{status}%'", "'%" . $status_lower . "%'", $sql);
                $sql = str_replace('"%{status}%"', '"%' . $status_lower . '%"', $sql);
                $sql = str_replace('{status}', $status_lower, $sql);
                $sql = str_replace('%{status}%', '%' . $status_lower . '%', $sql);
                
                error_log('SQL after status replacement: ' . substr($sql, 0, 200));
            } else {
                // If pattern requires status but we couldn't extract it, log warning
                if (strpos($sql_template, '{status}') !== false) {
                    error_log('WARNING: Pattern requires status but extraction failed!');
                }
            }
            
            // Replace amount placeholders (amount, min_amount, max_amount)
            if (!empty($amounts)) {
                if (isset($amounts['amount'])) {
                    $sql = str_replace('{amount}', $amounts['amount'], $sql);
                }
                if (isset($amounts['min_amount'])) {
                    $sql = str_replace('{min_amount}', $amounts['min_amount'], $sql);
                }
                if (isset($amounts['max_amount'])) {
                    $sql = str_replace('{max_amount}', $amounts['max_amount'], $sql);
                }
                // Generic replacement for any amount
                foreach ($amounts as $key => $value) {
                    $sql = str_replace('{' . $key . '}', $value, $sql);
                }
            }
            
            // Replace number placeholders (days, count, limit, number, stars, percent)
            if (!empty($numbers)) {
                foreach ($numbers as $key => $value) {
                    $sql = str_replace('{' . $key . '}', $value, $sql);
                }
                // Generic replacements
                if (isset($numbers['number'])) {
                    $sql = str_replace('{limit}', $numbers['number'], $sql);
                    $sql = str_replace('{count}', $numbers['number'], $sql);
                }
            }
            
            // Extract team lead name
            $team_lead_name = $this->extract_team_lead_name($message);
            if ($team_lead_name) {
                $sql = str_replace('{team_lead_name}', $team_lead_name, $sql);
            }
            
            // Extract project names for comparison queries
            $project_names = $this->extract_multiple_project_names($message);
            if (!empty($project_names)) {
                if (isset($project_names['project1'])) {
                    $sql = str_replace('{project1}', $project_names['project1'], $sql);
                    $sql = str_replace('%{project1}%', '%' . $project_names['project1'] . '%', $sql);
                }
                if (isset($project_names['project2'])) {
                    $sql = str_replace('{project2}', $project_names['project2'], $sql);
                    $sql = str_replace('%{project2}%', '%' . $project_names['project2'] . '%', $sql);
                }
            }
            
            // Extract date range for date-based queries
            $date_range = $this->extract_date_range($message);
            if (!empty($date_range)) {
                if (isset($date_range['start_date'])) {
                    $sql = str_replace('{start_date}', $date_range['start_date'], $sql);
                }
                if (isset($date_range['end_date'])) {
                    $sql = str_replace('{end_date}', $date_range['end_date'], $sql);
                }
                if (isset($date_range['period'])) {
                    $sql = str_replace('{period}', $date_range['period'], $sql);
                }
            }
            
            // If template still has placeholders, try to extract from pattern parameters
            if (isset($pattern['parameters_extracted']) && !empty($pattern['parameters_extracted'])) {
                $params = json_decode($pattern['parameters_extracted'], true);
                if (is_array($params)) {
                    foreach ($params as $key => $value) {
                        $sql = str_replace('{' . $key . '}', $value, $sql);
                        $sql = str_replace("'%{" . $key . "}%'", "'%" . strtolower($value) . "%'", $sql);
                    }
                }
            }
            
            // If SQL still has placeholders, return null (pattern not usable)
            if (strpos($sql, '{') !== false) {
                error_log('ERROR: Pattern template still has placeholders after filling: ' . substr($sql, 0, 200));
                error_log('Remaining placeholders: ' . preg_replace('/[^{]*/', '', $sql));
                return null;
            }
            
            error_log('Pattern template filled successfully');
            return $sql;
        } catch (\Exception $e) {
            error_log('Pattern template filling exception: ' . $e->getMessage());
            error_log('Pattern template filling exception trace: ' . $e->getTraceAsString());
            return null;
        } catch (\Error $e) {
            error_log('Pattern template filling fatal error: ' . $e->getMessage());
            error_log('Pattern template filling fatal error file: ' . $e->getFile() . ' line: ' . $e->getLine());
            return null;
        }
    }
    
    /**
     * Extract client name from message with multiple patterns
     * Handles: single quotes, double quotes, unquoted names, long names with special characters
     */
    private function extract_client_name($message) {
        try {
            // Status keywords that should NOT be treated as client names
            $status_keywords = ['hold', 'open', 'closed', 'completed', 'canceled', 'paid', 'unpaid', 'overdue', 'draft', 'new', 'active', 'inactive', 'pending', 'in progress', 'on hold', 'paused', 'suspended', 'finished', 'done'];
            
            // First try quoted (MOST RELIABLE) - handles both single and double quotes
            // Pattern: 'Easy Padhai', "Easy Padhai", 'Fasc Ai Ventures Pvt. Ltd.'
            // Also handle incomplete quotes (missing closing quote)
            // IMPROVED: Better quote handling - prioritize quoted names even with "for for" patterns
            if (preg_match('/["\']([^"\']+)["\']/', $message, $matches)) {
                $name = trim($matches[1]);
                
                // Clean up: remove leading "for" if present
                $name = preg_replace('/^for\s+/i', '', $name);
                $name = trim($name);
                
                // Check if it's a status keyword (not a client name)
                $name_lower = strtolower($name);
                if (in_array($name_lower, $status_keywords)) {
                    error_log('extract_client_name: Quoted text is a status keyword, not a client name: ' . $name);
                    return null;
                }
                
                // Check if it's actually a client name (not a project name)
                // Project names usually have keywords like "project", "website", etc.
                if (!preg_match('/\b(project|website|application|app|system|software|amc|service|design|development)\b/i', $name)) {
                    error_log('extract_client_name: Found quoted client name: ' . $name);
                    return $name;
                } else {
                    error_log('extract_client_name: Quoted text appears to be project name, skipping: ' . $name);
                }
            }
            
            // Handle incomplete quotes (e.g., "for 'Easy Padhai" without closing quote)
            // IMPROVED: Better handling of incomplete quotes
            if (preg_match('/["\']([^"\']+)$/', $message, $matches)) {
                $name = trim($matches[1]);
                
                // Clean up: remove leading "for" if present
                $name = preg_replace('/^for\s+/i', '', $name);
                $name = trim($name);
                
                $name_lower = strtolower($name);
                
                // Check if it's a status keyword
                if (in_array($name_lower, $status_keywords)) {
                    error_log('extract_client_name: Incomplete quoted text is a status keyword: ' . $name);
                    return null;
                }
                
                // Only use if it looks like a client name (starts with capital, has multiple words)
                if (preg_match('/^[A-Z][a-z]+(?:\s+[A-Z][a-z]+)+/', $name)) {
                    if (!preg_match('/\b(project|website|application|app|system|software|amc|service|design|development)\b/i', $name)) {
                        error_log('extract_client_name: Found incomplete quoted client name: ' . $name);
                        return $name;
                    }
                }
            }
            
            // Pattern: "for 'Easy Padhai'", "we have for 'Easy Padhai'"
            if (preg_match('/\b(?:for|we have)\s+["\']?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+(?:Pvt|Ltd|LLC|Inc|Corp|LLP))?)+)["\']?\s+client/i', $message, $matches)) {
                $name = trim($matches[1]);
                error_log('extract_client_name: Found client name from "for" pattern: ' . $name);
                return $name;
            }
            
            // Pattern: "projects Easy Padhai has", "invoices Easy Padhai"
            if (preg_match('/\b(?:projects?|invoices?|tasks?|leads?)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+(?:Pvt|Ltd|LLC|Inc|Corp|LLP))?)+)(?:\s+(?:has|client))?/i', $message, $matches)) {
                $name = trim($matches[1]);
                error_log('extract_client_name: Found client name from entity pattern: ' . $name);
                return $name;
            }
            
            // Pattern: "Easy Padhai client", "Easy Padhai has"
            if (preg_match('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+(?:Pvt|Ltd|LLC|Inc|Corp|LLP))?)+)\s+(?:has|client)/i', $message, $matches)) {
                $name = trim($matches[1]);
                error_log('extract_client_name: Found client name from "has/client" pattern: ' . $name);
                return $name;
            }
            
            // Pattern: "How many project we have for Easy Padhai" (without quotes, after "for")
            // This should be checked BEFORE generic "for/of" pattern
            // More flexible pattern: allows single word names like "Easy Padhai" (2 words minimum)
            // IMPROVED: Handle "for for" pattern by removing duplicate "for"
            if (preg_match('/\b(?:we have|have)\s+(?:projects?|invoices?|tasks?)\s+(?:for\s+)?(?:for\s+)?(?:client\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $message, $matches)) {
                $name = trim($matches[1]);
                // Remove leading "for" if present
                $name = preg_replace('/^for\s+/i', '', $name);
                $name = trim($name);
                // Check if it's a status keyword
                if (!in_array(strtolower($name), $status_keywords)) {
                    error_log('extract_client_name: Found client name from "we have for" pattern: ' . $name);
                    return $name;
                }
            }
            
            // Pattern: "for Easy Padhai", "of Easy Padhai" (without quotes)
            // More flexible: allows 2+ word names
            // IMPROVED: Handle "for for" pattern
            if (preg_match('/\b(?:for\s+)?(?:for\s+)?(?:client\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)(?:\s+client)?/i', $message, $matches)) {
                $name = trim($matches[1]);
                // Remove leading "for" if present
                $name = preg_replace('/^for\s+/i', '', $name);
                $name = trim($name);
                // Check if it's a status keyword
                if (!in_array(strtolower($name), $status_keywords)) {
                    error_log('extract_client_name: Found client name from "for/of" pattern: ' . $name);
                    return $name;
                }
            }
            
            error_log('extract_client_name: No client name extracted from message');
            return null;
        } catch (\Exception $e) {
            error_log('extract_client_name exception: ' . $e->getMessage());
            return null;
        } catch (\Error $e) {
            error_log('extract_client_name fatal error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Normalize client name input to avoid matching issues
     */
    private function normalize_client_name_input($name) {
        if ($name === null) {
            return '';
        }
        $name = trim($name, " \t\n\r\0\x0B\"'");
        if ($name === '') {
            return '';
        }
        // Remove control chars and non-breaking spaces
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = preg_replace('/[\xC2\xA0]/u', ' ', $name);
        // Collapse multiple spaces
        $name = preg_replace('/\s+/', ' ', $name);
        return trim($name);
    }
    
    private function build_client_name_slug($name) {
        $normalized = $this->normalize_client_name_input($name);
        if ($normalized === '') {
            return '';
        }
        // Keep only alphanumeric characters for slug comparison
        $slug = strtolower($normalized);
        $slug = preg_replace('/[^a-z0-9]/', '', $slug);
        return $slug;
    }
    
    private function find_client_row_by_name($db, $client_name) {
        if (!$db) {
            return null;
        }
        
        $clients_table = $db->prefixTable('clients');
        $normalized = $this->normalize_client_name_input($client_name);
        if ($normalized === '') {
            return null;
        }
        
        $escaped = $db->escapeLikeString($normalized);
        $client_sql = "SELECT id, company_name FROM $clients_table WHERE deleted = 0 AND LOWER(TRIM(company_name)) LIKE LOWER('%{$escaped}%') LIMIT 1";
        $client_result = $db->query($client_sql)->getRow();
        if ($client_result) {
            return $client_result;
        }
        
        // Fallback: compare slug (remove punctuation/spaces)
        $slug = $this->build_client_name_slug($normalized);
        if ($slug === '') {
            return null;
        }
        $slug_escaped = $db->escapeLikeString($slug);
        $client_sql_slug = "SELECT id, company_name FROM $clients_table 
            WHERE deleted = 0 AND LOWER(
                REPLACE(
                    REPLACE(
                        REPLACE(
                            REPLACE(
                                REPLACE(
                                    REPLACE(TRIM(company_name), '.', ''),
                                ',', ''),
                            ' ', ''),
                        '-', ''),
                    '&', ''),
                '''', '')
            ) LIKE LOWER('%{$slug_escaped}%') LIMIT 1";
        $client_result = $db->query($client_sql_slug)->getRow();
        return $client_result ?: null;
    }
    
    /**
     * Extract project name from message
     */
    private function extract_project_name($message) {
        try {
            // Quoted project names (improved to handle partial matches)
            if (preg_match('/["\']([^"\']*(?:project|website|application|app|system|software|amc|service|design|development|enhancement|improvement|re-design|re-development)[^"\']*)["\']/i', $message, $matches)) {
                $name = trim($matches[1]);
                // Remove common words that might interfere
                $name = preg_replace('/\b(the|a|an|of|for|is|are|was|were)\b/i', '', $name);
                $name = trim($name);
                if (!empty($name)) {
                    error_log('extract_project_name: Found quoted project name: ' . $name);
                    return $name;
                }
            }
            
            // Pattern: "price of Zalonspa Website project", "cost of FASC AI Website Re-Design project"
            // Improved to handle "Re-Design", "Re-Development", etc.
            if (preg_match('/\b(?:price|cost|budget|amount|value|quoted|estimated|assigned)\s+of\s+(?:the\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)*(?:\s+(?:Re-?Design|Re-?Development|project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app))?)/i', $message, $matches)) {
                $name = trim($matches[1]);
                // Extract the project type if mentioned
                if (preg_match('/\b(project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app|re-design|re-development)\b/i', $message, $type_matches)) {
                    $name .= ' ' . strtolower($type_matches[1]);
                }
                error_log('extract_project_name: Found project name from "price/cost of" pattern: ' . $name);
                return $name;
            }
            
            // Pattern: "Zalonspa Website project", "FASC AI Website Re-Design"
            if (preg_match('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)*(?:\s+(?:Re-?Design|Re-?Development))?)\s+(?:project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app)/i', $message, $matches)) {
                $name = trim($matches[1]);
                // Add the project type if mentioned
                if (preg_match('/\b(project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app|re-design|re-development)\b/i', $message, $type_matches)) {
                    $name .= ' ' . strtolower($type_matches[1]);
                }
                error_log('extract_project_name: Found project name from entity pattern: ' . $name);
                return $name;
            }
            
            // Pattern: "the Zalonspa Website project" (with "the")
            if (preg_match('/\bthe\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)*(?:\s+(?:Re-?Design|Re-?Development))?)\s+(?:project|website|application|app|system|software|amc|service)/i', $message, $matches)) {
                $name = trim($matches[1]);
                if (preg_match('/\b(project|website|application|app|system|software|amc|service|enhancement|improvement|features?|web|app|re-design|re-development)\b/i', $message, $type_matches)) {
                    $name .= ' ' . strtolower($type_matches[1]);
                }
                error_log('extract_project_name: Found project name from "the" pattern: ' . $name);
                return $name;
            }
            
            error_log('extract_project_name: No project name extracted from message');
            return null;
        } catch (\Exception $e) {
            error_log('extract_project_name exception: ' . $e->getMessage());
            return null;
        } catch (\Error $e) {
            error_log('extract_project_name fatal error: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Extract amounts from message (supports 50,000, 100k, etc.)
     */
    private function extract_amounts($message) {
        $amounts = [];
        
        // Extract amounts with commas: 50,000, 100,000
        if (preg_match('/\b(\d{1,3}(?:,\d{3})*(?:\.\d+)?)\b/', $message, $matches)) {
            $amount = str_replace(',', '', $matches[1]);
            $amounts['amount'] = $amount;
        }
        
        // Extract "above 50,000", "over 100,000"
        if (preg_match('/\b(?:above|over|more than|greater than)\s+(\d{1,3}(?:,\d{3})*)\b/i', $message, $matches)) {
            $amounts['amount'] = str_replace(',', '', $matches[1]);
        }
        
        // Extract "between 20,000 and 60,000"
        if (preg_match('/\bbetween\s+(\d{1,3}(?:,\d{3})*)\s+and\s+(\d{1,3}(?:,\d{3})*)\b/i', $message, $matches)) {
            $amounts['min_amount'] = str_replace(',', '', $matches[1]);
            $amounts['max_amount'] = str_replace(',', '', $matches[2]);
        }
        
        // Extract "less than 10,000", "under 50,000"
        if (preg_match('/\b(?:less than|under|below)\s+(\d{1,3}(?:,\d{3})*)\b/i', $message, $matches)) {
            $amounts['amount'] = str_replace(',', '', $matches[1]);
        }
        
        // Extract "100k", "50k" format
        if (preg_match('/\b(\d+)\s*k\b/i', $message, $matches)) {
            $amounts['amount'] = $matches[1] * 1000;
        }
        
        return $amounts;
    }
    
    /**
     * Extract status from message
     * Handles: "status 'hold'", "status hold", "on hold", "projects hold", etc.
     * IMPROVED: Better pattern matching and status keyword recognition
     */
    private function extract_status($message) {
        try {
            // Pattern: "status 'hold'", "status 'open'", "status \"hold\""
            if (preg_match('/status\s+["\']([^"\']+)["\']/i', $message, $matches)) {
                $status = trim($matches[1]);
                error_log('extract_status: Found quoted status: ' . $status);
                return strtolower($status);
            }
            
            // Pattern: "status hold", "status open", "projects status hold" (without quotes)
            // IMPROVED: More flexible pattern matching - also handles "projects status 'hold'" with quotes
            if (preg_match('/\b(?:projects?|invoices?|tasks?|leads?)\s+(?:status\s+)?["\']?([a-z]+)["\']?/i', $message, $matches) ||
                preg_match('/status\s+["\']?([a-z]+)["\']?/i', $message, $matches)) {
                $status = trim($matches[1]);
                // Validate it's actually a status keyword (expanded list)
                $status_keywords_list = ['hold', 'open', 'closed', 'completed', 'canceled', 'cancelled', 'paid', 'unpaid', 'overdue', 'draft', 'new', 'active', 'inactive', 'pending', 'paused', 'suspended', 'finished', 'done', 'in progress', 'on hold'];
                $status_lower = strtolower($status);
                if (in_array($status_lower, $status_keywords_list)) {
                    error_log('extract_status: Found unquoted status: ' . $status_lower);
                    return $status_lower;
                }
            }
            
            // Pattern: "projects on hold", "invoices paid", "projects hold"
            $status_keywords = [
                'hold' => ['hold', 'on hold', 'paused', 'suspended'],
                'open' => ['open', 'active', 'ongoing', 'current'],
                'closed' => ['closed', 'completed', 'finished', 'done'],
                'completed' => ['completed', 'finished', 'done'],
                'canceled' => ['canceled', 'cancelled', 'cancelled'],
                'paid' => ['paid', 'fully paid', 'payment received'],
                'unpaid' => ['unpaid', 'not paid', 'pending payment'],
                'overdue' => ['overdue', 'past due', 'late payment'],
                'draft' => ['draft'],
                'new' => ['new', 'fresh'],
                'active' => ['active', 'ongoing', 'in progress'],
                'inactive' => ['inactive', 'inactive']
            ];
            
            foreach ($status_keywords as $canonical => $variations) {
                foreach ($variations as $variation) {
                    if (preg_match('/\b' . preg_quote($variation, '/') . '\b/i', $message)) {
                        error_log('extract_status: Found status keyword: ' . $canonical . ' (matched: ' . $variation . ')');
                        return $canonical;
                    }
                }
            }
            
            error_log('extract_status: No status extracted from message');
            return null;
        } catch (\Exception $e) {
            error_log('extract_status exception: ' . $e->getMessage());
            return null;
        } catch (\Error $e) {
            error_log('extract_status fatal error: ' . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Extract numbers from message (days, counts, stars, percent)
     */
    private function extract_numbers($message) {
        $numbers = [];
        
        // Extract "30 days", "more than 30 days"
        if (preg_match('/\b(\d+)\s+day/i', $message, $matches)) {
            $numbers['days'] = $matches[1];
            $numbers['number'] = $matches[1];
        }
        
        // Extract "4 stars", "above 4 stars"
        if (preg_match('/\b(\d+)\s+star/i', $message, $matches)) {
            $numbers['stars'] = $matches[1];
        }
        
        // Extract "15%", "above 15%"
        if (preg_match('/\b(\d+)\s*%/i', $message, $matches)) {
            $numbers['percent'] = $matches[1];
        }
        
        // Extract generic numbers
        if (preg_match('/\b(\d+)\b/', $message, $matches)) {
            if (!isset($numbers['number'])) {
                $numbers['number'] = $matches[1];
            }
        }
        
        return $numbers;
    }
    
    /**
     * Extract team lead name from message
     */
    private function extract_team_lead_name($message) {
        // Pattern: "team lead Amit Srivastav"
        if (preg_match('/team\s+lead\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $message, $matches)) {
            return trim($matches[1]);
        }
        
        return null;
    }
    
    /**
     * Extract multiple project names for comparison queries
     * IMPROVED: Better pattern matching for various comparison formats
     */
    private function extract_multiple_project_names($message) {
        $projects = [];
        
        try {
            // Pattern: "between project Mobile Application and Web App"
            if (preg_match('/between\s+(?:project\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)\s+and\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)/i', $message, $matches)) {
                $projects['project1'] = trim($matches[1]);
                $projects['project2'] = trim($matches[2]);
                error_log('extract_multiple_project_names: Found projects from "between" pattern: ' . $projects['project1'] . ' and ' . $projects['project2']);
                return $projects;
            }
            
            // Pattern: "difference between Mobile Application and Web App"
            if (preg_match('/difference\s+between\s+(?:project\s+)?([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)\s+and\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)/i', $message, $matches)) {
                $projects['project1'] = trim($matches[1]);
                $projects['project2'] = trim($matches[2]);
                error_log('extract_multiple_project_names: Found projects from "difference between" pattern: ' . $projects['project1'] . ' and ' . $projects['project2']);
                return $projects;
            }
            
            // Pattern: "Mobile Application vs Web App"
            if (preg_match('/([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)\s+vs\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)+)/i', $message, $matches)) {
                $projects['project1'] = trim($matches[1]);
                $projects['project2'] = trim($matches[2]);
                error_log('extract_multiple_project_names: Found projects from "vs" pattern: ' . $projects['project1'] . ' and ' . $projects['project2']);
                return $projects;
            }
            
            error_log('extract_multiple_project_names: No multiple project names extracted');
            return $projects;
        } catch (\Exception $e) {
            error_log('extract_multiple_project_names exception: ' . $e->getMessage());
            return $projects;
        } catch (\Error $e) {
            error_log('extract_multiple_project_names fatal error: ' . $e->getMessage());
            return $projects;
        }
    }
    
    /**
     * Extract date range from message
     * Handles: "last month", "last quarter", "last 6 months", "this year", etc.
     */
    private function extract_date_range($message) {
        $date_range = [];
        
        try {
            // Pattern: "last month", "this month", "this year"
            if (preg_match('/\b(this month|this year|last month|last year)\b/i', $message, $matches)) {
                $period = strtolower(trim($matches[1]));
                if ($period === 'this month') {
                    $date_range['period'] = 'this_month';
                    $date_range['start_date'] = date('Y-m-01');
                    $date_range['end_date'] = date('Y-m-t');
                } elseif ($period === 'this year') {
                    $date_range['period'] = 'this_year';
                    $date_range['start_date'] = date('Y-01-01');
                    $date_range['end_date'] = date('Y-12-31');
                } elseif ($period === 'last month') {
                    $date_range['period'] = 'last_month';
                    $date_range['start_date'] = date('Y-m-01', strtotime('first day of last month'));
                    $date_range['end_date'] = date('Y-m-t', strtotime('last day of last month'));
                } elseif ($period === 'last year') {
                    $date_range['period'] = 'last_year';
                    $date_range['start_date'] = date('Y-01-01', strtotime('-1 year'));
                    $date_range['end_date'] = date('Y-12-31', strtotime('-1 year'));
                }
                error_log('extract_date_range: Found period: ' . $date_range['period']);
                return $date_range;
            }
            
            // Pattern: "last quarter", "this quarter"
            if (preg_match('/\b(last quarter|this quarter)\b/i', $message, $matches)) {
                $period = strtolower(trim($matches[1]));
                if ($period === 'last quarter') {
                    $date_range['period'] = 'last_quarter';
                    $current_month = (int)date('m');
                    $current_quarter = ceil($current_month / 3);
                    $last_quarter = $current_quarter - 1;
                    if ($last_quarter < 1) {
                        $last_quarter = 4;
                        $year = (int)date('Y') - 1;
                    } else {
                        $year = (int)date('Y');
                    }
                    $start_month = ($last_quarter - 1) * 3 + 1;
                    $end_month = $last_quarter * 3;
                    $date_range['start_date'] = sprintf('%04d-%02d-01', $year, $start_month);
                    $date_range['end_date'] = sprintf('%04d-%02d-%02d', $year, $end_month, cal_days_in_month(CAL_GREGORIAN, $end_month, $year));
                } elseif ($period === 'this quarter') {
                    $date_range['period'] = 'this_quarter';
                    $current_month = (int)date('m');
                    $current_quarter = ceil($current_month / 3);
                    $year = (int)date('Y');
                    $start_month = ($current_quarter - 1) * 3 + 1;
                    $end_month = $current_quarter * 3;
                    $date_range['start_date'] = sprintf('%04d-%02d-01', $year, $start_month);
                    $date_range['end_date'] = sprintf('%04d-%02d-%02d', $year, $end_month, cal_days_in_month(CAL_GREGORIAN, $end_month, $year));
                }
                error_log('extract_date_range: Found quarter period: ' . $date_range['period']);
                return $date_range;
            }
            
            // Pattern: "last 6 months", "last 3 months", etc.
            if (preg_match('/\blast\s+(\d+)\s+months?\b/i', $message, $matches)) {
                $months = (int)$matches[1];
                $date_range['period'] = 'last_' . $months . '_months';
                $date_range['start_date'] = date('Y-m-01', strtotime("-$months months"));
                $date_range['end_date'] = date('Y-m-t');
                error_log('extract_date_range: Found last N months: ' . $months);
                return $date_range;
            }
            
            // Pattern: "last 6 months", "last 3 months", etc. (alternative format)
            if (preg_match('/\b(?:in|during|over)\s+the\s+last\s+(\d+)\s+months?\b/i', $message, $matches)) {
                $months = (int)$matches[1];
                $date_range['period'] = 'last_' . $months . '_months';
                $date_range['start_date'] = date('Y-m-01', strtotime("-$months months"));
                $date_range['end_date'] = date('Y-m-t');
                error_log('extract_date_range: Found "in the last N months": ' . $months);
                return $date_range;
            }
            
            // Pattern: "fiscal year", "this fiscal year"
            if (preg_match('/\b(this fiscal year|last fiscal year|fiscal year)\b/i', $message, $matches)) {
                $period = strtolower(trim($matches[1]));
                // Assuming fiscal year starts in April (common in many countries)
                $current_month = (int)date('m');
                $current_year = (int)date('Y');
                if ($current_month >= 4) {
                    $fiscal_start_year = $current_year;
                } else {
                    $fiscal_start_year = $current_year - 1;
                }
                
                if ($period === 'this fiscal year' || $period === 'fiscal year') {
                    $date_range['period'] = 'this_fiscal_year';
                    $date_range['start_date'] = sprintf('%04d-04-01', $fiscal_start_year);
                    $date_range['end_date'] = sprintf('%04d-03-31', $fiscal_start_year + 1);
                } elseif ($period === 'last fiscal year') {
                    $date_range['period'] = 'last_fiscal_year';
                    $date_range['start_date'] = sprintf('%04d-04-01', $fiscal_start_year - 1);
                    $date_range['end_date'] = sprintf('%04d-03-31', $fiscal_start_year);
                }
                error_log('extract_date_range: Found fiscal year period: ' . $date_range['period']);
                return $date_range;
            }
            
            error_log('extract_date_range: No date range extracted');
            return $date_range;
        } catch (\Exception $e) {
            error_log('extract_date_range exception: ' . $e->getMessage());
            return $date_range;
        } catch (\Error $e) {
            error_log('extract_date_range fatal error: ' . $e->getMessage());
            return $date_range;
        }
    }
    
    /**
     * Get project price by project name
     */
    private function get_project_price($project_name, $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $projects_table = $db->prefixTable('projects');
            
            // IMPROVED: Better fuzzy matching for project names
            $project_name_clean = trim($project_name);
            $project_name_lower = strtolower($project_name_clean);
            
            // Try exact match first
            $sql = "SELECT id, title, price FROM $projects_table WHERE deleted = 0 AND LOWER(title) LIKE ? LIMIT 1";
            $result = $db->query($sql, ['%' . $project_name_lower . '%']);
            $project = $result->getRow();
            
            // If not found, try partial matching (remove common words)
            if (!$project) {
                $project_name_parts = explode(' ', $project_name_lower);
                $project_name_parts = array_filter($project_name_parts, function($part) {
                    return !in_array($part, ['the', 'a', 'an', 'of', 'for', 'is', 'are', 'was', 'were', 'project', 'website', 'application', 'app', 'system', 'software', 'amc', 'service']);
                });
                if (!empty($project_name_parts)) {
                    $project_name_search = implode(' ', $project_name_parts);
                    $sql = "SELECT id, title, price FROM $projects_table WHERE deleted = 0 AND LOWER(title) LIKE ? LIMIT 1";
                    $result = $db->query($sql, ['%' . $project_name_search . '%']);
                    $project = $result->getRow();
                }
            }
            
            if (!$project) {
                return $return_raw ? "Project not found" : "I couldn't find a project matching '$project_name'.";
            }
            
            if ($return_raw) {
                return "Project: {$project->title}, Price: " . to_currency($project->price);
            }
            
            return "The price of '{$project->title}' project is " . to_currency($project->price) . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting project price: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while getting project price. Please try again.";
        }
    }
    
    /**
     * Get price difference between two projects
     */
    private function get_project_price_difference($project1_name, $project2_name, $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $projects_table = $db->prefixTable('projects');
            
            // Get first project
            $sql1 = "SELECT id, title, price FROM $projects_table WHERE deleted = 0 AND LOWER(title) LIKE ? LIMIT 1";
            $result1 = $db->query($sql1, ['%' . strtolower($project1_name) . '%']);
            $project1 = $result1->getRow();
            
            // Get second project
            $sql2 = "SELECT id, title, price FROM $projects_table WHERE deleted = 0 AND LOWER(title) LIKE ? LIMIT 1";
            $result2 = $db->query($sql2, ['%' . strtolower($project2_name) . '%']);
            $project2 = $result2->getRow();
            
            if (!$project1 || !$project2) {
                $missing = [];
                if (!$project1) $missing[] = $project1_name;
                if (!$project2) $missing[] = $project2_name;
                return $return_raw ? "Projects not found: " . implode(', ', $missing) : "I couldn't find one or both projects: " . implode(' and ', $missing) . ".";
            }
            
            $difference = abs($project1->price - $project2->price);
            $higher_project = $project1->price > $project2->price ? $project1 : $project2;
            $lower_project = $project1->price > $project2->price ? $project2 : $project1;
            
            if ($return_raw) {
                return "Price difference: " . to_currency($difference) . " ({$higher_project->title} is higher)";
            }
            
            return "The price difference between '{$project1->title}' and '{$project2->title}' is " . to_currency($difference) . ". '{$higher_project->title}' has a higher price (" . to_currency($higher_project->price) . ") than '{$lower_project->title}' (" . to_currency($lower_project->price) . ").";
        } catch (Exception $e) {
            log_message('error', 'Error getting project price difference: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error while calculating the price difference. Please try again.";
        }
    }
    
    /**
     * Get average invoice amount (client-specific or overall)
     */
    private function get_average_invoice_amount($client_name = null, $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $invoices_table = $db->prefixTable('invoices');
            $clients_table = $db->prefixTable('clients');
            
            if ($client_name) {
                $sql = "SELECT AVG(i.invoice_total) as avg_amount FROM $invoices_table i 
                        INNER JOIN $clients_table c ON i.client_id = c.id 
                        WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 
                        AND LOWER(c.company_name) LIKE ?";
                $result = $db->query($sql, ['%' . strtolower($client_name) . '%']);
            } else {
                $sql = "SELECT AVG(invoice_total) as avg_amount FROM $invoices_table WHERE deleted = 0";
                $result = $db->query($sql);
            }
            
            $row = $result->getRow();
            $avg = $row->avg_amount ?? 0;
            
            if ($return_raw) {
                return "Average invoice amount: " . to_currency($avg);
            }
            
            if ($client_name) {
                return "The average invoice amount for '$client_name' is " . to_currency($avg) . ".";
            } else {
                return "The average invoice amount is " . to_currency($avg) . ".";
            }
        } catch (Exception $e) {
            log_message('error', 'Error getting average invoice amount: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get total revenue (with optional date range)
     */
    private function get_total_revenue($period = 'all', $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $invoices_table = $db->prefixTable('invoices');
            
            $where = "WHERE deleted = 0";
            if ($period === 'this_month') {
                $where .= " AND YEAR(bill_date) = YEAR(CURDATE()) AND MONTH(bill_date) = MONTH(CURDATE())";
            } elseif ($period === 'this_year') {
                $where .= " AND YEAR(bill_date) = YEAR(CURDATE())";
            } elseif ($period === 'last_month') {
                $where .= " AND YEAR(bill_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(bill_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))";
            } elseif ($period === 'last_quarter') {
                $where .= " AND bill_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)";
            }
            
            $sql = "SELECT SUM(invoice_total) as total FROM $invoices_table $where";
            $result = $db->query($sql);
            $row = $result->getRow();
            $total = $row->total ?? 0;
            
            if ($return_raw) {
                $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : ($period === 'last_month' ? 'last month' : ($period === 'last_quarter' ? 'last quarter' : 'overall')));
                return "Total revenue ($period_text): " . to_currency($total);
            }
            
            $period_text = $period === 'this_month' ? 'this month' : ($period === 'this_year' ? 'this year' : ($period === 'last_month' ? 'last month' : ($period === 'last_quarter' ? 'last quarter' : 'overall')));
            return "Total revenue $period_text is " . to_currency($total) . ".";
        } catch (Exception $e) {
            log_message('error', 'Error getting total revenue: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get projects by budget range
     */
    private function get_projects_by_budget_range($min_amount = null, $max_amount = null, $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $projects_table = $db->prefixTable('projects');
            
            $where = "WHERE deleted = 0";
            if ($min_amount !== null) {
                $where .= " AND price >= " . floatval($min_amount);
            }
            if ($max_amount !== null) {
                $where .= " AND price <= " . floatval($max_amount);
            }
            
            $sql = "SELECT COUNT(*) as total FROM $projects_table $where";
            $result = $db->query($sql);
            $row = $result->getRow();
            $count = $row->total ?? 0;
            
            if ($return_raw) {
                $range_text = '';
                if ($min_amount !== null && $max_amount !== null) {
                    $range_text = "between " . to_currency($min_amount) . " and " . to_currency($max_amount);
                } elseif ($min_amount !== null) {
                    $range_text = "above " . to_currency($min_amount);
                } elseif ($max_amount !== null) {
                    $range_text = "below " . to_currency($max_amount);
                }
                return "Projects with budget $range_text: $count";
            }
            
            $range_text = '';
            if ($min_amount !== null && $max_amount !== null) {
                $range_text = "between " . to_currency($min_amount) . " and " . to_currency($max_amount);
            } elseif ($min_amount !== null) {
                $range_text = "above " . to_currency($min_amount);
            } elseif ($max_amount !== null) {
                $range_text = "below " . to_currency($max_amount);
            }
            
            return "You have $count project" . ($count != 1 ? 's' : '') . " with budget $range_text.";
        } catch (Exception $e) {
            log_message('error', 'Error getting projects by budget range: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Get invoices by status and client
     */
    private function get_invoices_by_status_and_client($client_name, $status = null, $return_raw = false) {
        try {
            $db = \Config\Database::connect();
            if (!$db) {
                throw new \Exception('Database connection failed');
            }
            $invoices_table = $db->prefixTable('invoices');
            $clients_table = $db->prefixTable('clients');
            
            $where = "WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE ?";
            $params = ['%' . strtolower($client_name) . '%'];
            
            if ($status) {
                if ($status === 'paid') {
                    $where .= " AND i.status = 'not_paid' AND (SELECT COALESCE(SUM(amount), 0) FROM " . $db->prefixTable('invoice_payments') . " WHERE invoice_id = i.id AND deleted = 0) >= i.invoice_total";
                } elseif ($status === 'unpaid') {
                    $where .= " AND i.status = 'not_paid' AND (SELECT COALESCE(SUM(amount), 0) FROM " . $db->prefixTable('invoice_payments') . " WHERE invoice_id = i.id AND deleted = 0) < i.invoice_total";
                } elseif ($status === 'overdue') {
                    $where .= " AND i.status = 'not_paid' AND i.due_date < CURDATE()";
                } else {
                    $where .= " AND i.status = ?";
                    $params[] = $status;
                }
            }
            
            $sql = "SELECT COUNT(*) as total FROM $invoices_table i INNER JOIN $clients_table c ON i.client_id = c.id $where";
            $result = $db->query($sql, $params);
            $row = $result->getRow();
            $count = $row->total ?? 0;
            
            if ($return_raw) {
                $status_text = $status ? " ($status)" : "";
                return "Invoices for '$client_name'$status_text: $count";
            }
            
            $status_text = $status ? " ($status)" : "";
            return "You have $count invoice" . ($count != 1 ? 's' : '') . " for '$client_name'$status_text.";
        } catch (Exception $e) {
            log_message('error', 'Error getting invoices by status and client: ' . $e->getMessage());
            return $return_raw ? "Error: " . $e->getMessage() : "I encountered an error. Please try again.";
        }
    }
    
    /**
     * Learn from successful query - extract pattern and store
     */
    private function learn_from_successful_query($message, $sql, $module) {
        try {
            // Don't block - run in background
            // This is called after response is sent, so it won't slow down user
            
            $db = \Config\Database::connect();
            $message_lower = strtolower(trim($message));
            
            // Normalize query to create pattern
            $pattern_text = $this->normalize_query_to_pattern($message_lower);
            $pattern_hash = md5($pattern_text);
            
            // Check if pattern already exists
            $existing = $db->table('rise_chatbot_patterns')
                ->where('pattern_hash', $pattern_hash)
                ->get()
                ->getRowArray();
            
            if ($existing) {
                // Update existing pattern - increase usage count
                $new_usage = $existing['usage_count'] + 1;
                $new_success_rate = (($existing['success_rate'] * $existing['usage_count']) + 1) / $new_usage;
                
                $db->table('rise_chatbot_patterns')
                    ->where('id', $existing['id'])
                    ->update([
                        'usage_count' => $new_usage,
                        'success_rate' => round($new_success_rate, 2),
                        'last_used' => date('Y-m-d H:i:s'),
                        'sql_template' => $sql // Update SQL if it's better
                    ]);
            } else {
                // Create new pattern
                $parameters = $this->extract_parameters_from_query($message_lower);
                
                $db->table('rise_chatbot_patterns')->insert([
                    'pattern_hash' => $pattern_hash,
                    'pattern_text' => $pattern_text,
                    'sql_template' => $sql,
                    'success_rate' => 1.00, // First use = 100% success
                    'usage_count' => 1,
                    'module' => $module,
                    'parameters_extracted' => json_encode($parameters),
                    'last_used' => date('Y-m-d H:i:s')
                ]);
            }
        } catch (\Exception $e) {
            error_log('Pattern learning error: ' . $e->getMessage());
        }
    }
    
    /**
     * Normalize query to create reusable pattern
     */
    private function normalize_query_to_pattern($query) {
        // Remove specific values and replace with placeholders
        $pattern = $query;
        
        // Replace client names with placeholder
        $pattern = preg_replace('/["\']([^"\']+)["\']/', '{client_name}', $pattern);
        
        // Replace status values
        $pattern = preg_replace('/status\s+["\']?([^"\'\s]+)["\']?/i', 'status {status}', $pattern);
        
        // Replace numbers
        $pattern = preg_replace('/\b\d+\b/', '{number}', $pattern);
        
        // Normalize common variations
        $pattern = preg_replace('/\b(how many|count|total|number of)\b/i', 'how many', $pattern);
        $pattern = preg_replace('/\b(show|display|list|give|get|fetch)\b/i', 'show', $pattern);
        $pattern = preg_replace('/\b(client|clients)\b/i', 'client', $pattern);
        $pattern = preg_replace('/\b(project|projects)\b/i', 'project', $pattern);
        $pattern = preg_replace('/\b(invoice|invoices)\b/i', 'invoice', $pattern);
        $pattern = preg_replace('/\b(lead|leads)\b/i', 'lead', $pattern);
        
        return trim($pattern);
    }
    
    /**
     * Extract parameters from query
     */
    private function extract_parameters_from_query($query) {
        $params = [];
        
        // Extract client name - handle both quoted and unquoted
        // First try quoted
        if (preg_match('/["\']([^"\']+)["\']/', $query, $matches)) {
            $params['client_name'] = $matches[1];
        } else {
            // Try to extract client name without quotes
            // Look for patterns like "projects Easy Padhai has", "invoices Easy Padhai", etc.
            // Common client name patterns (2+ words, capitalized)
            if (preg_match('/\b(projects|invoices|tasks|leads|clients)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $query, $matches)) {
                $params['client_name'] = $matches[2];
            } elseif (preg_match('/\b(how many|name|title|sum|total)\s+(?:projects|invoices|tasks)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $query, $matches)) {
                $params['client_name'] = $matches[2];
            } elseif (preg_match('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\s+(?:has|client)/i', $query, $matches)) {
                $params['client_name'] = $matches[1];
            }
        }
        
        // Extract status
        if (preg_match('/status\s+["\']?([^"\'\s]+)["\']?/i', $query, $matches)) {
            $params['status'] = $matches[1];
        }
        
        // Extract numbers
        if (preg_match('/\b(\d+)\b/', $query, $matches)) {
            $params['number'] = $matches[1];
        }
        
        return $params;
    }
    
    /**
     * Update pattern usage statistics
     */
    private function update_pattern_usage($pattern_id) {
        try {
            $db = \Config\Database::connect();
            
            $pattern = $db->table('rise_chatbot_patterns')
                ->where('id', $pattern_id)
                ->get()
                ->getRowArray();
            
            if ($pattern) {
                $new_usage = $pattern['usage_count'] + 1;
                $new_success_rate = (($pattern['success_rate'] * $pattern['usage_count']) + 1) / $new_usage;
                
                $db->table('rise_chatbot_patterns')
                    ->where('id', $pattern_id)
                    ->update([
                        'usage_count' => $new_usage,
                        'success_rate' => round($new_success_rate, 2),
                        'last_used' => date('Y-m-d H:i:s')
                    ]);
            }
        } catch (\Exception $e) {
            error_log('Pattern usage update error: ' . $e->getMessage());
        }
    }
    
    /**
     * Learn from user feedback
     */
    private function learn_from_feedback($query_id) {
        try {
            $db = \Config\Database::connect();
            
            // Get query and feedback
            $query = $db->table('rise_chatbot_queries')
                ->where('id', $query_id)
                ->get()
                ->getRowArray();
            
            if (!$query || !$query['success']) {
                return;
            }
            
            $feedback = $db->table('rise_chatbot_feedback')
                ->where('query_id', $query_id)
                ->orderBy('timestamp', 'DESC')
                ->get()
                ->getRowArray();
            
            if (!$feedback) {
                return;
            }
            
            // If negative feedback, reduce pattern success rate
            if ($feedback['was_helpful'] == 0 || ($feedback['rating'] && $feedback['rating'] < 3)) {
                // Find pattern used for this query
                $pattern_text = $this->normalize_query_to_pattern(strtolower($query['query_text']));
                $pattern_hash = md5($pattern_text);
                
                $pattern = $db->table('rise_chatbot_patterns')
                    ->where('pattern_hash', $pattern_hash)
                    ->get()
                    ->getRowArray();
                
                if ($pattern) {
                    // Reduce success rate
                    $new_usage = $pattern['usage_count'] + 1;
                    $new_success_rate = (($pattern['success_rate'] * $pattern['usage_count']) + 0) / $new_usage;
                    
                    $db->table('rise_chatbot_patterns')
                        ->where('id', $pattern['id'])
                        ->update([
                            'usage_count' => $new_usage,
                            'success_rate' => round($new_success_rate, 2)
                        ]);
                }
            }
        } catch (\Exception $e) {
            error_log('Feedback learning error: ' . $e->getMessage());
        }
    }
    
    /**
     * Train system - analyze all successful queries and learn patterns
     * Can be called manually or via cron
     */
    function train_system() {
        header('Content-Type: application/json');
        
        try {
            $db = \Config\Database::connect();
            $patterns_learned = 0;
            $patterns_updated = 0;
            
            // Get all successful queries from last 30 days
            $successful_queries = $db->table('rise_chatbot_queries')
                ->where('success', 1)
                ->where('method_used', 'dynamic_sql')
                ->where('sql_generated IS NOT NULL')
                ->where('timestamp >=', date('Y-m-d H:i:s', strtotime('-30 days')))
                ->orderBy('timestamp', 'DESC')
                ->get()
                ->getResultArray();
            
            foreach ($successful_queries as $query) {
                $message = $query['query_text'];
                $sql = $query['sql_generated'];
                $module = $query['module_detected'] ?? 'unknown';
                
                if (empty($sql)) {
                    continue;
                }
                
                // Learn pattern
                $message_lower = strtolower(trim($message));
                $pattern_text = $this->normalize_query_to_pattern($message_lower);
                $pattern_hash = md5($pattern_text);
                
                $existing = $db->table('rise_chatbot_patterns')
                    ->where('pattern_hash', $pattern_hash)
                    ->get()
                    ->getRowArray();
                
                if ($existing) {
                    // Update existing
                    $new_usage = $existing['usage_count'] + 1;
                    $new_success_rate = (($existing['success_rate'] * $existing['usage_count']) + 1) / $new_usage;
                    
                    $db->table('rise_chatbot_patterns')
                        ->where('id', $existing['id'])
                        ->update([
                            'usage_count' => $new_usage,
                            'success_rate' => round($new_success_rate, 2),
                            'last_used' => date('Y-m-d H:i:s'),
                            'sql_template' => $sql
                        ]);
                    $patterns_updated++;
                } else {
                    // Create new
                    $parameters = $this->extract_parameters_from_query($message_lower);
                    
                    $db->table('rise_chatbot_patterns')->insert([
                        'pattern_hash' => $pattern_hash,
                        'pattern_text' => $pattern_text,
                        'sql_template' => $sql,
                        'success_rate' => 1.00,
                        'usage_count' => 1,
                        'module' => $module,
                        'parameters_extracted' => json_encode($parameters),
                        'last_used' => date('Y-m-d H:i:s')
                    ]);
                    $patterns_learned++;
                }
            }
            
            // Clean up old/low-quality patterns
            $db->table('rise_chatbot_patterns')
                ->where('success_rate <', 0.50)
                ->where('usage_count <', 3)
                ->where('last_used <', date('Y-m-d H:i:s', strtotime('-90 days')))
                ->delete();
            
            echo json_encode([
                'success' => true,
                'message' => 'Training completed',
                'patterns_learned' => $patterns_learned,
                'patterns_updated' => $patterns_updated,
                'total_queries_analyzed' => count($successful_queries)
            ]);
        } catch (\Exception $e) {
            echo json_encode([
                'success' => false,
                'error' => $e->getMessage()
            ]);
        }
        exit();
    }
}

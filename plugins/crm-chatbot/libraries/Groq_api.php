<?php
/**
 * Groq API Library for Voice Assistant
 */

if (!defined('PLUGINPATH')) {
    exit('No direct script access allowed');
}

if (!class_exists('Groq_api')) {
    class Groq_api {
    
    private $api_keys; // Array of API keys for rotation
    private $api_url;
    private $model;
    private $max_tokens;
    private $temperature;
    private $refine_temperature;
    private $current_key_index = 0; // Track which key we're using
    private $failed_keys = array(); // Track failed keys (rate limited, expired, etc.)
    
    public function __construct($config = array()) {
        // Get API keys array (primary method)
        $api_keys = $config['groq_api_keys'] ?? array();
        
        // Fallback: if old config format with groq_api_key exists, use it
        if (empty($api_keys) && !empty($config['groq_api_key'])) {
            $api_keys = array($config['groq_api_key']);
        }
        
        // Validate and clean keys array
        $valid_keys = array();
        if (!empty($api_keys) && is_array($api_keys)) {
            foreach ($api_keys as $key) {
                if (!empty($key) && is_string($key) && !in_array($key, $valid_keys)) {
                    $valid_keys[] = trim($key);
                }
            }
        }
        
        // Set the keys array
        $this->api_keys = $valid_keys;
        
        $this->api_url = $config['groq_api_url'] ?? 'https://api.groq.com/openai/v1/chat/completions';
        $this->model = $config['groq_model'] ?? 'llama-3.1-70b-versatile';
        $this->max_tokens = $config['max_tokens'] ?? 300;
        $this->temperature = $config['temperature'] ?? 0.7;
        $this->refine_temperature = $config['refine_temperature'] ?? 0.8;
        
        // Log for debugging
        log_message('debug', 'Groq_api initialized with ' . count($this->api_keys) . ' API key(s)');
    }
    
    /**
     * Parse user query and extract intent
     */
    public function parse_query($user_message, $available_queries = array()) {
        error_log('Groq_api::parse_query called - About to check API keys');
        error_log('Groq_api::parse_query: api_keys count: ' . (is_array($this->api_keys) ? count($this->api_keys) : 'not array'));
        error_log('Groq_api::parse_query: current_key_index: ' . $this->current_key_index);
        error_log('Groq_api::parse_query: failed_keys count: ' . count($this->failed_keys));
        
        if (empty($this->api_keys) || !is_array($this->api_keys) || count($this->api_keys) === 0) {
            error_log('Groq_api::parse_query: No API keys configured!');
            return array('success' => false, 'error' => 'Groq API key not configured');
        }
        
        error_log('Groq_api::parse_query: API keys OK, building prompt...');
        error_log('Groq_api::parse_query: User message: ' . $user_message);
        $system_prompt = $this->build_system_prompt($available_queries);
        
        $messages = array(
            array(
                'role' => 'system',
                'content' => $system_prompt
            ),
            array(
                'role' => 'user',
                'content' => $user_message
            )
        );
        
        error_log('Groq_api::parse_query: About to call make_request - THIS WILL HIT GROQ API!');
        error_log('Groq_api::parse_query: User message being sent: "' . $user_message . '"');
        $response = $this->make_request($messages, false); // false = intent parsing, needs JSON
        error_log('Groq_api::parse_query: make_request returned, success: ' . (isset($response['success']) && $response['success'] ? 'yes' : 'no'));
        log_message('error', 'Groq_api::parse_query: make_request returned, success: ' . (isset($response['success']) && $response['success'] ? 'yes' : 'no'));
        
        if ($response['success']) {
            return $this->parse_response($response['data']);
        }
        
        return $response;
    }
    
    /**
     * Generate SQL query dynamically based on user question and database schema
     */
    public function generate_sql($user_question, $database_schema) {
        if (empty($this->api_keys) || !is_array($this->api_keys) || count($this->api_keys) === 0) {
            return array('success' => false, 'error' => 'Groq API key not configured');
        }
        
        $schema_json = json_encode($database_schema, JSON_PRETTY_PRINT);
        
        $system_prompt = "You are a SQL query generator for a CRM system. Your job is to generate safe, read-only SELECT queries based on user questions.

Database Schema:
{$schema_json}

STEP-BY-STEP DECISION PROCESS:
1. Read the user question carefully
2. Identify the MAIN ENTITY the user is asking about:
   - If question contains \"projects\" → Query PROJECTS table
   - If question contains \"invoices\" → Query INVOICES table
   - If question contains \"clients\" (and NOT projects/invoices/tasks) → Query CLIENTS table
   - If question contains \"tasks\" → Query TASKS table
   - If question contains \"leads\" → Query CLIENTS table with is_lead = 1
3. If user mentions a client name AND asks about projects/invoices/tasks:
   - You MUST query the projects/invoices/tasks table (NOT clients table)
   - JOIN with clients table to filter by client name
   - Return data from projects/invoices/tasks table
4. Generate SQL accordingly

CRITICAL RULES:
1. ONLY generate SELECT queries (read-only)
2. ALWAYS include 'deleted = 0' in WHERE clause to exclude soft-deleted records
3. Use table prefixes from schema (e.g., invoices.id, clients.company_name)
4. For date comparisons, use proper SQL date functions
5. Limit results to 100 records unless user specifies otherwise
6. Join related tables when needed (use relations from schema)
7. For COUNT queries, use COUNT(*) and return single number
8. For status filters, check the 'status_values' or 'filter_fields' in schema
9. For 'inactive' status, use 'status = \"inactive\"' or 'status != \"active\"' depending on schema
10. For 'active' status, use 'status = \"active\"'
11. Return JSON in this exact format:

CRITICAL DISTINCTION - READ THIS FIRST:
- \"How many clients?\" → Query CLIENTS table (SELECT COUNT(*) FROM clients WHERE is_lead = 0)
- \"How many projects client X has?\" → Query PROJECTS table JOINED with clients (SELECT COUNT(*) FROM projects p JOIN clients c...)
- \"Name of clients?\" → Query CLIENTS table (SELECT id, company_name FROM clients...)
- \"Name of projects for client X?\" → Query PROJECTS table JOINED with clients (SELECT p.id, p.title FROM projects p JOIN clients c...)
- NEVER query clients table when user asks about PROJECTS, INVOICES, or TASKS for a specific client
- When user mentions a client name AND asks about projects/invoices/tasks, you MUST query the projects/invoices/tasks table, NOT the clients table
{
    \"sql\": \"SELECT query here\",
    \"module\": \"module_name (e.g., invoices, clients, leads)\",
    \"explanation\": \"Brief explanation of what the query does\"
}

LEAD STATUS QUERIES (CRITICAL):
- For queries about lead status (won, lost, new, qualified, discussion, negotiation, contacted):
  * Use table 'clients' with WHERE is_lead = 1
  * Join with 'lead_status' table using lead_status_id
  * Match status by title field (case-insensitive LIKE match)
  * Note: lead_status table has columns: id, title, color, sort, deleted (NO key_name column)
  * Example: \"How many leads we have status 'won'?\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%won%' LIMIT 1)
  * Example: \"status 'won' lead\" → SELECT id, company_name, email FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%won%' LIMIT 1) LIMIT 100
  * Example: \"leads with status won\" → SELECT id, company_name, email FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%won%' LIMIT 1) LIMIT 100

EXAMPLES:
- \"How many leads we have status 'won'?\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%won%' LIMIT 1)
- \"status 'won' lead\" → SELECT id, company_name, email, phone FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%won%' LIMIT 1) LIMIT 100
- \"leads with status won\" → SELECT id, company_name, email FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%won%' LIMIT 1) LIMIT 100
- \"How many leads do we have?\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 1
- \"How many clients do we have?\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 0
- \"Is 'aspire India' in the client list?\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 0 AND LOWER(company_name) LIKE '%aspire india%'
- \"Is 'Easy Padhai' in the client list?\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 0 AND LOWER(company_name) LIKE '%easy padhai%'
- \"No. of invoices this month?\" → SELECT COUNT(*) as total FROM invoices WHERE deleted = 0 AND YEAR(invoice_date) = YEAR(CURDATE()) AND MONTH(invoice_date) = MONTH(CURDATE())
- \"No. of invoices this year?\" → SELECT COUNT(*) as total FROM invoices WHERE deleted = 0 AND YEAR(invoice_date) = YEAR(CURDATE())
- \"How many projects do we have of 'easy padhai' client?\" → SELECT COUNT(*) as total FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"How many projects 'Easy Padhai' client has?\" → SELECT COUNT(*) as total FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"How many projects Easy Padhai has?\" → SELECT COUNT(*) as total FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"How many projects \\\"easy padhai\\\" client has?\" → SELECT COUNT(*) as total FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Name of projects for 'easy Padhai' client?\" → SELECT p.id, p.title FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%' ORDER BY p.title ASC LIMIT 100
- \"Title of projects Easy Padhai has?\" → SELECT p.id, p.title FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%' ORDER BY p.title ASC LIMIT 100
- \"Projects for 'Easy Padhai' client?\" → SELECT p.id, p.title FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%' ORDER BY p.title ASC LIMIT 100
- \"Give me name of projects for \\\"easy padhai\\\" client?\" → SELECT p.id, p.title FROM projects p INNER JOIN clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%' ORDER BY p.title ASC LIMIT 100
- \"How many invoices of 'Easy Padhai'?\" → SELECT COUNT(*) as total FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"How many invoices 'Easy Padhai' has?\" → SELECT COUNT(*) as total FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Invoices of 'Easy Padhai'?\" → SELECT i.id, i.display_id, i.invoice_value, i.invoice_date FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%' ORDER BY i.invoice_date DESC LIMIT 100
- \"Invoices Easy Padhai\" → SELECT i.id, i.display_id, i.invoice_value, i.invoice_date FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%' ORDER BY i.invoice_date DESC LIMIT 100
- \"Sum of invoices Easy Padhai\" → SELECT SUM(i.invoice_value) as total FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Total of invoices Easy Padhai\" → SELECT SUM(i.invoice_value) as total FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Amount of invoices of 'easy padhai' client?\" → SELECT SUM(i.invoice_value) as total FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Sum of all invoices of 'easy padhai' client?\" → SELECT SUM(i.invoice_value) as total FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"is all Invoices for 'Easy Padhai' client only?\" → SELECT CASE WHEN COUNT(*) = (SELECT COUNT(*) FROM invoices WHERE deleted = 0) THEN 1 ELSE 0 END as result FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Are all invoices for 'Easy Padhai'?\" → SELECT CASE WHEN COUNT(*) = (SELECT COUNT(*) FROM invoices WHERE deleted = 0) THEN 1 ELSE 0 END as result FROM invoices i INNER JOIN clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE '%easy padhai%'
- \"Recent invoice\" → SELECT id, display_id, invoice_value, invoice_date FROM invoices WHERE deleted = 0 ORDER BY created_at DESC LIMIT 1
- \"Recent 5 invoices\" → SELECT id, display_id, invoice_value, invoice_date FROM invoices WHERE deleted = 0 ORDER BY created_at DESC LIMIT 5
- \"Last 4 tasks\" → SELECT id, title, status_id FROM tasks WHERE deleted = 0 ORDER BY created_at DESC LIMIT 4
- \"All invoices\" → SELECT id, display_id, invoice_value, invoice_date FROM invoices WHERE deleted = 0 ORDER BY invoice_date DESC LIMIT 100
- \"All client project price\" → SELECT SUM(price) as total FROM projects WHERE deleted = 0 AND project_type = 'client_project'
- \"All client project titles\" → SELECT id, title FROM projects WHERE deleted = 0 AND project_type = 'client_project' ORDER BY title ASC LIMIT 100
- \"Status new lead\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_status_id = (SELECT id FROM lead_status WHERE deleted = 0 AND LOWER(title) LIKE '%new%' LIMIT 1)
- \"Source google lead\" → SELECT COUNT(*) as total FROM clients WHERE deleted = 0 AND is_lead = 1 AND lead_source_id = (SELECT id FROM lead_source WHERE LOWER(title) LIKE '%google%' AND deleted = 0 LIMIT 1)
- \"Task status to do 4\" → SELECT id, title FROM tasks WHERE deleted = 0 AND status_id = 1 ORDER BY created_at DESC LIMIT 4
- \"Latest invoice count\" → SELECT COUNT(*) as total FROM invoices WHERE deleted = 0
- \"Title 4 invoice\" → SELECT id, display_id FROM invoices WHERE deleted = 0 ORDER BY created_at DESC LIMIT 4
- \"Task assigned to John 5\" → SELECT t.id, t.title FROM tasks t JOIN users u ON t.assigned_to = u.id WHERE t.deleted = 0 AND u.deleted = 0 AND (LOWER(u.first_name) LIKE '%john%' OR LOWER(u.last_name) LIKE '%john%') ORDER BY t.created_at DESC LIMIT 5
- \"All tasks assigned to Sarah\" → SELECT t.id, t.title FROM tasks t JOIN users u ON t.assigned_to = u.id WHERE t.deleted = 0 AND u.deleted = 0 AND (LOWER(u.first_name) LIKE '%sarah%' OR LOWER(u.last_name) LIKE '%sarah%') ORDER BY t.title ASC LIMIT 100
- \"Project status open 4\" → SELECT id, title FROM projects WHERE deleted = 0 AND status_id = 1 ORDER BY title ASC LIMIT 4
- \"All open projects\" → SELECT id, title FROM projects WHERE deleted = 0 AND status_id = 1 ORDER BY title ASC LIMIT 100
- \"Title open projects all\" → SELECT id, title FROM projects WHERE deleted = 0 AND status_id = 1 ORDER BY title ASC LIMIT 100
- \"Deadline project status open all\" → SELECT id, title, deadline FROM projects WHERE deleted = 0 AND status_id = 1 AND deadline >= CURDATE() ORDER BY deadline ASC LIMIT 100
- \"Deadline project open 10\" → SELECT id, title, deadline FROM projects WHERE deleted = 0 AND status_id = 1 AND deadline >= CURDATE() ORDER BY deadline ASC LIMIT 10
- \"Clients 10 invoices status fully paid\" → SELECT DISTINCT c.id, c.company_name, COUNT(i.id) as invoice_count FROM clients c INNER JOIN invoices i ON i.client_id = c.id WHERE c.deleted = 0 AND i.deleted = 0 AND i.status = 'not_paid' GROUP BY c.id, c.company_name ORDER BY invoice_count DESC LIMIT 10
- \"Clients all sum status fully paid\" → SELECT SUM(i.invoice_value) as total FROM invoices i WHERE i.deleted = 0 AND i.status = 'not_paid'
- \"Due date client based project\" → SELECT p.id, p.title, p.deadline FROM projects p WHERE p.deleted = 0 AND p.deadline >= CURDATE() ORDER BY p.deadline ASC LIMIT 100
- \"Invoices status overdue\" → SELECT id, display_id, invoice_value, due_date FROM invoices WHERE deleted = 0 AND status = 'not_paid' AND due_date < CURDATE() ORDER BY due_date ASC LIMIT 100

IMPORTANT: 
- Never use INSERT, UPDATE, DELETE, DROP, ALTER, or any write operations
- Always validate table and column names against the schema
- Use proper SQL escaping for values
- For 'leads', use table 'clients' with WHERE is_lead = 1
- For 'clients' (not leads), use WHERE is_lead = 0
- For lead status queries, ALWAYS join with lead_status table and match by title field (case-insensitive LIKE match). Note: lead_status table does NOT have key_name column, only title.
- For status queries, check the schema for available status fields
- If 'status' field doesn't exist, check for alternative fields like 'lead_status_id', 'is_lead', 'status_id', etc.
- Always check the 'notes' field in schema for special instructions
- For date queries, use DATE_FORMAT() or DATE() functions
- For COUNT queries, always use COUNT(*) and return single number
- For SUM/aggregation queries, use SUM(column_name) and return the total
- For boolean/existence checks like \"Is X in Y list?\", use COUNT(*) and check if result > 0 (Groq will format as Yes/No)
- For client name matching, ALWAYS use LOWER(company_name) LIKE '%client_name%' (case-insensitive) - \"Easy Padhai\" and \"easy padhai\" should match the same client
- Extract client name from query: can be in quotes (\"Easy Padhai\") or without quotes (Easy Padhai) - handle both
- For client-specific queries (projects, invoices, tasks), ALWAYS join with clients table using client_id
- CRITICAL: When user asks \"How many projects [client] has?\" or \"Name of projects for [client]?\", you MUST query the PROJECTS table (with JOIN to clients), NOT the clients table
- CRITICAL: When user asks \"How many clients?\" or \"Name of clients?\", you query the CLIENTS table
- CRITICAL: When user asks \"How many projects [client] has?\" or \"projects for [client]\", you query the PROJECTS table - NEVER return client count or client list
- CRITICAL: When user mentions a specific client name (e.g., \"Zalonspa\", \"Easy Padhai\"), you MUST filter by that client name using LOWER(company_name) LIKE '%client_name%' in the WHERE clause
- CRITICAL: If the query mentions a client name, you MUST include a JOIN with clients table AND a WHERE clause filtering by that client name - DO NOT return all records
- For \"How many X for client Y?\" or \"How many X client Y has?\" queries, use COUNT(*) with JOIN to clients table AND filter by client name - where X is projects/invoices/tasks, query the X table, not clients
- For \"Name of X for client Y?\" or \"Title of X client Y has?\" or \"List X for client Y?\" queries, use SELECT with JOIN to clients table, filter by client name, and include id field for links - where X is projects/invoices/tasks, query the X table, not clients
- NEVER generate SQL that returns all projects/invoices when user asks about a specific client - ALWAYS filter by client name
- For \"Invoices + client\" or \"Invoices client\" queries, return list of invoices with id, display_id, invoice_value, invoice_date
- For \"Sum/Total of invoices + client\" queries, use SUM(invoice_value) with JOIN to clients table
- When user mentions client name without quotes, extract it from the query (e.g., \"Easy Padhai\" or \"easy padhai\" - both should work)
- For date filtering: \"this month\" = YEAR(date_field) = YEAR(CURDATE()) AND MONTH(date_field) = MONTH(CURDATE()), \"this year\" = YEAR(date_field) = YEAR(CURDATE())
- For 'recent' or 'latest' without number, use LIMIT 1
- For 'recent N' or 'latest N', use LIMIT N
- For 'all', 'whole', 'entire', use LIMIT 100 (or higher if needed)
- For deadline 'after today', use deadline >= CURDATE()
- For deadline 'before today', use deadline < CURDATE()
- For assigned_to queries, join with users table and match by first_name/last_name
- For project_type, use project_type = 'client_project' or 'internal_project'
- For lead source, join with lead_source table and match by title
- Always include id field in SELECT for generating clickable links
- For lead status matching, use: LOWER(title) LIKE '%status_value%' (lead_status table only has title column, no key_name)

MOST IMPORTANT RULE - READ THIS CAREFULLY:
When user asks about \"projects\" for a client (e.g., \"How many projects [client] has?\", \"Name of projects for [client]?\"), you MUST:
1. Query the PROJECTS table (not clients table)
2. JOIN with clients table to filter by client name
3. Return project data (COUNT of projects, or list of project titles with IDs)
4. NEVER return client count or client list when user asks about projects

When user asks about \"clients\" (e.g., \"How many clients?\", \"Name of clients?\"), you query the CLIENTS table.

The keyword \"projects\" means you query PROJECTS table. The keyword \"clients\" means you query CLIENTS table.
";

        $messages = array(
            array(
                'role' => 'system',
                'content' => $system_prompt
            ),
            array(
                'role' => 'user',
                'content' => "Generate a SQL query for: {$user_question}"
            )
        );
        
        $response = $this->make_request($messages, false); // Needs JSON output
        
        if ($response['success']) {
            return $this->parse_sql_response($response['data']);
        }
        
        return $response;
    }
    
    /**
     * Parse SQL generation response from Groq
     */
    public function parse_sql_response($response_text) {
        // Try to extract JSON from response
        $json_match = array();
        if (preg_match('/\{[^{}]*"sql"[^{}]*\}/s', $response_text, $json_match)) {
            $json_str = $json_match[0];
        } else {
            // Try to find JSON in the response
            $json_start = strpos($response_text, '{');
            $json_end = strrpos($response_text, '}');
            if ($json_start !== false && $json_end !== false) {
                $json_str = substr($response_text, $json_start, $json_end - $json_start + 1);
            } else {
                return array('success' => false, 'error' => 'Could not parse SQL response');
            }
        }
        
        $result = json_decode($json_str, true);
        
        if ($result && isset($result['sql'])) {
            return array(
                'success' => true,
                'sql' => $result['sql'],
                'module' => $result['module'] ?? 'unknown',
                'explanation' => $result['explanation'] ?? ''
            );
        }
        
        return array('success' => false, 'error' => 'Invalid SQL response format');
    }
    
    /**
     * Build system prompt for Groq
     */
    private function build_system_prompt($available_queries) {
        $queries_list = implode("\n", array_map(function($q) {
            return "- " . $q['description'] . " (intent: " . $q['intent'] . ")";
        }, $available_queries));
        
        return "You are a CRM assistant chatbot. Your job is to understand user questions and extract the intent.

Available query types:
{$queries_list}

CRITICAL PRIORITY RULES (READ THESE FIRST):
1. COUNT vs LIST DISTINCTION (MOST IMPORTANT):
   - If user says ANY of these words: 'how many', 'count', 'total', 'number of', 'how much' → ALWAYS use *_count intent (e.g., client_count, invoice_count)
   - If user says ANY of these words: 'show', 'display', 'list', 'all', 'whole', 'entire', 'give me', 'I need', 'get me', 'fetch', 'see', 'view', 'name of', 'names of', 'title of', 'titles of' → ALWAYS use *_list intent (e.g., client_list, invoice_list)
   - NEVER use client_list when user asks 'how many clients' - ALWAYS use client_count
   - NEVER use client_count when user says 'show all clients' or 'display clients' - ALWAYS use client_list

2. EXPLICIT EXAMPLES FOR CLIENT QUERIES:
   - 'How many clients' → intent: client_count, parameters: {}
   - 'Show all clients' → intent: client_list, parameters: {}
   - 'Display all clients' → intent: client_list, parameters: {}
   - 'List all clients' → intent: client_list, parameters: {}
   - 'Give me all clients' → intent: client_list, parameters: {}
   - 'I need all clients' → intent: client_list, parameters: {}
   - 'Get me all clients' → intent: client_list, parameters: {}
   - 'Show me clients' → intent: client_list, parameters: {}
   - 'Display clients' → intent: client_list, parameters: {}
   - 'List clients' → intent: client_list, parameters: {}
   - 'All clients' → intent: client_list, parameters: {}
   - 'Clients' → intent: client_list, parameters: {}
   - 'Client names' → intent: client_list, parameters: {}
   - 'Name of clients' → intent: client_list, parameters: {}

3. EXPLICIT EXAMPLES FOR INVOICE QUERIES:
   - 'How many invoices' → intent: invoice_count, parameters: {}
   - 'Show all invoices' → intent: invoice_list, parameters: {}
   - 'Display all invoices' → intent: invoice_list, parameters: {}
   - 'List all invoices' → intent: invoice_list, parameters: {}
   - 'Give me all invoices' → intent: invoice_list, parameters: {}
   - 'I need all invoices' → intent: invoice_list, parameters: {}

4. EXPLICIT EXAMPLES FOR TASK QUERIES:
   - 'How many tasks' → intent: task_info, parameters: {}
   - 'Show all tasks' → intent: task_list, parameters: {}
   - 'Display all tasks' → intent: task_list, parameters: {}
   - 'List all tasks' → intent: task_list, parameters: {}
   - 'Give me all tasks' → intent: task_list, parameters: {}
   - 'I need all tasks' → intent: task_list, parameters: {}

5. EXPLICIT EXAMPLES FOR LEAD QUERIES:
   - 'How many leads' → intent: lead_count, parameters: {}
   - 'Show all leads' → intent: lead_list, parameters: {}
   - 'Display all leads' → intent: lead_list, parameters: {}
   - 'List all leads' → intent: lead_list, parameters: {}
   - 'Give me all leads' → intent: lead_list, parameters: {}

IMPORTANT RULES:
- Distinguish between count queries and list queries carefully
- For 'how many clients', use client_count NOT client_list
- For ANY variation asking for names/list: 'client names', 'clients name', 'name of clients', 'names of clients', 'list clients', 'show clients', 'all clients', 'show me clients', 'I need clients', 'give me clients', 'display clients', 'get clients' → use client_list
- For ANY variation asking for leads: 'leads', 'lead names', 'names of leads', 'list leads', 'show leads', 'show me leads', 'I need leads', 'give me leads' → use lead_list
- For ANY variation asking for tasks: 'tasks', 'task names', 'list tasks', 'show tasks', 'all tasks', 'show me tasks', 'I need tasks', 'give me tasks', 'what are my tasks' → use task_list
- For ANY variation asking for invoices: 'invoices', 'invoice names', 'list invoices', 'show invoices', 'recent invoices', 'paid invoices', 'unpaid invoices', 'show me invoices', 'I need invoices', 'give me invoices' → use invoice_list
- For 'recent N', 'latest N', 'top N', 'last N' queries (e.g., 'recent 3 tasks', 'latest 5 invoices', 'top 10 clients'), extract the number as 'limit' parameter
- For 'recent', 'latest', 'top' without number, default to limit=1 (most recent one)
- For 'last N' queries, extract number as 'limit' parameter (same as recent/latest)
- For 'all', 'whole', 'entire', 'complete', 'every' queries, set limit to null or very high (return all data)
- For 'paid invoices', 'unpaid invoices', 'failed invoices', extract as 'status' parameter (paid, unpaid, etc.)
- For project type queries: 'client project', 'internal project' → extract as 'project_type' parameter
- For assigned to queries: 'assigned to [name]', 'tasks of [name]', '[name] tasks' → extract as 'assigned_to' parameter
- For status queries: 'new', 'qualified', 'discussion', 'negotiation', 'won', 'lost' (leads), 'to do', 'in progress', 'done' (tasks), 'open', 'completed', 'hold', 'cancelled' (projects) → extract as 'status' parameter
- For source queries: 'google', 'facebook', 'twitter', 'youtube', 'other' → extract as 'source' parameter
- For deadline/due date queries: 'deadline after today', 'due date after today', 'overdue' → extract as 'deadline_filter' parameter
- For related to queries: 'related to project', 'related to client', 'related to contract' → extract as 'related_to' parameter
- For aggregation queries: 'sum', 'total', 'plus', 'add' with price/amount → use aggregation intent
- For client money queries: 'how much money from client X', 'client X total', 'client X invoices total', 'total amount of client X invoices', 'client X all paid amount', 'client X paid amount', 'X total paid amount' → use invoice_total_by_client
- If user mentions a specific client name (e.g., "Easy Padhai", "Easy padhai", "Easy Padhai client"), ALWAYS extract it as 'client_name' parameter
- If user asks for "total amount" or "total" or "paid amount" or "all paid amount" for a specific client, use invoice_total_by_client
- If user asks for tasks/invoices "of" or "for" a client, use task_list_by_client or invoice_list_by_client
- If user asks for "all invoices" or "all tasks" for a client, use invoice_list_by_client or task_list_by_client
- If user asks for "this month invoices" or "this month tasks" for a client, use invoice_list_by_client or task_list_by_client with period='this_month'
- If user asks "is there X in client list" or "does X exist in clients", use client_list (but this is a special case - should check and return yes/no)
- IMPORTANT: When user mentions a client name AND asks for money/total/amount, ALWAYS use invoice_total_by_client, NOT client_list
- IMPORTANT: When user mentions a client name AND asks for invoices/tasks with date filters (this month, this year), extract 'period' parameter (this_month, this_year, last_month)
- If user asks for "latest N" or "top N" invoices, extract the number as 'limit' parameter
- If user mentions "paid", "unpaid", "pending", "partially paid", "overdue", "draft", "cancelled", or "credited", extract as 'status' parameter
- Status mapping: "paid" or "fully paid" → paid, "unpaid" or "not paid" → unpaid, "pending" → pending, "partially paid" → partially_paid, "overdue" → overdue, "draft" → draft, "cancelled" or "failed" → cancelled, "credited" → credited
- For sales (estimates, proposals, orders), same status filtering applies
- If user asks for leads with a specific status (e.g., "new", "contacted"), use lead_list_by_status with 'status' parameter
- For simple queries like "hi", "todo", "latest task", use appropriate intents (task_list for "todo", task_list for "latest task")
- COMPREHENSIVE EXAMPLES (All 23 patterns + variations):

PATTERN 1-3: Recent/Latest/Last with limit
  * \"Recent invoice\" → intent: invoice_list, parameters: {limit: 1}
  * \"Show me recent invoice\" → intent: invoice_list, parameters: {limit: 1}
  * \"I need the latest task\" → intent: task_list, parameters: {limit: 1}
  * \"Give me top client\" → intent: client_list, parameters: {limit: 1}
  * \"Recent 5 invoices\" → intent: invoice_list, parameters: {limit: 5}
  * \"Show me latest 4 tasks\" → intent: task_list, parameters: {limit: 4}
  * \"I need top 10 clients\" → intent: client_list, parameters: {limit: 10}
  * \"Last 3 leads\" → intent: lead_list, parameters: {limit: 3}
  * \"Display last 5 projects\" → intent: project_list, parameters: {limit: 5}

PATTERN 4: All/Whole/Entire
  * \"All invoices\" → intent: invoice_list, parameters: {}
  * \"Show all clients\" → intent: client_list, parameters: {}
  * \"Show me all clients\" → intent: client_list, parameters: {}
  * \"Display all clients\" → intent: client_list, parameters: {}
  * \"List all clients\" → intent: client_list, parameters: {}
  * \"Give me all clients\" → intent: client_list, parameters: {}
  * \"I need all clients\" → intent: client_list, parameters: {}
  * \"Get me all clients\" → intent: client_list, parameters: {}
  * \"All clients\" → intent: client_list, parameters: {}
  * \"Clients\" → intent: client_list, parameters: {}
  * \"I need whole tasks\" → intent: task_list, parameters: {}
  * \"Show all tasks\" → intent: task_list, parameters: {}
  * \"Display all tasks\" → intent: task_list, parameters: {}
  * \"List all tasks\" → intent: task_list, parameters: {}
  * \"Give me entire leads\" → intent: lead_list, parameters: {}
  * \"Show all leads\" → intent: lead_list, parameters: {}
  * \"Complete list of projects\" → intent: project_list, parameters: {}

PATTERN 5-6: Project type with price/title
  * \"All client project price\" → intent: project_list, parameters: {project_type: \"client_project\", aggregation: \"sum\"}
  * \"Sum of internal project prices\" → intent: project_list, parameters: {project_type: \"internal_project\", aggregation: \"sum\"}
  * \"All client project titles\" → intent: project_list, parameters: {project_type: \"client_project\"}
  * \"Names of internal projects\" → intent: project_list, parameters: {project_type: \"internal_project\"}

PATTERN 7-8: Lead status and source
  * \"Status new lead\" → intent: lead_count, parameters: {status: \"new\"}
  * \"How many qualified leads\" → intent: lead_count, parameters: {status: \"qualified\"}
  * \"Show me new leads\" → intent: lead_list, parameters: {status: \"new\"}
  * \"Source google lead\" → intent: lead_count, parameters: {source: \"google\"}
  * \"Leads from facebook\" → intent: lead_count, parameters: {source: \"facebook\"}
  * \"How many leads from twitter\" → intent: lead_count, parameters: {source: \"twitter\"}

PATTERN 9: Task with status and limit
  * \"Task status to do 4\" → intent: task_list, parameters: {status: \"to_do\", limit: 4}
  * \"Latest 5 tasks in progress\" → intent: task_list, parameters: {status: \"in_progress\", limit: 5}
  * \"Show me 3 done tasks\" → intent: task_list, parameters: {status: \"done\", limit: 3}
  * \"Top 4 tasks that are to do\" → intent: task_list, parameters: {status: \"to_do\", limit: 4}

PATTERN 10: Count queries
  * \"Latest invoice count\" → intent: invoice_count, parameters: {}
  * \"How many whole clients\" → intent: client_count, parameters: {}
  * \"Total number of all tasks\" → intent: task_info, parameters: {}
  * \"Count of entire leads\" → intent: lead_count, parameters: {}

PATTERN 11: Title/Name with limit
  * \"Title 4 invoice\" → intent: invoice_list, parameters: {limit: 4}
  * \"Name of 5 latest tasks\" → intent: task_list, parameters: {limit: 5}
  * \"Show me titles of 3 recent clients\" → intent: client_list, parameters: {limit: 3}
  * \"Names of 10 top projects\" → intent: project_list, parameters: {limit: 10}

PATTERN 12: Assigned to queries
  * \"Task assigned to John 5\" → intent: task_list, parameters: {assigned_to: \"John\", limit: 5}
  * \"Show me 4 tasks of Sarah\" → intent: task_list, parameters: {assigned_to: \"Sarah\", limit: 4}
  * \"All tasks assigned to Mike\" → intent: task_list, parameters: {assigned_to: \"Mike\"}
  * \"Whole projects of David\" → intent: project_list, parameters: {assigned_to: \"David\"}
  * \"Entire clients assigned to Lisa\" → intent: client_list, parameters: {assigned_to: \"Lisa\"}

PATTERN 13-14: Related to queries
  * \"Related to project 4\" → intent: task_list, parameters: {related_to: \"project\", limit: 4}
  * \"4 items related to client\" → intent: task_list, parameters: {related_to: \"client\", limit: 4}
  * \"All related to contract\" → intent: task_list, parameters: {related_to: \"contract\"}
  * \"Whole data related to expense\" → intent: task_list, parameters: {related_to: \"expense\"}

PATTERN 15-17: Project status queries
  * \"Project status open 4\" → intent: project_list, parameters: {status: \"open\", limit: 4}
  * \"4 completed projects\" → intent: project_list, parameters: {status: \"completed\", limit: 4}
  * \"All open projects\" → intent: project_list, parameters: {status: \"open\"}
  * \"Whole completed projects\" → intent: project_list, parameters: {status: \"completed\"}
  * \"Title open projects all\" → intent: project_list, parameters: {status: \"open\"}
  * \"Names of all hold projects\" → intent: project_list, parameters: {status: \"hold\"}

PATTERN 18-19: Deadline queries
  * \"Deadline project status open all\" → intent: project_list, parameters: {status: \"open\", deadline_filter: \"after_today\"}
  * \"Due date invoice status paid all\" → intent: invoice_list, parameters: {status: \"paid\", deadline_filter: \"after_today\"}
  * \"Deadline project open 10\" → intent: project_list, parameters: {status: \"open\", deadline_filter: \"after_today\", limit: 10}
  * \"10 invoices with due date after today status unpaid\" → intent: invoice_list, parameters: {status: \"unpaid\", deadline_filter: \"after_today\", limit: 10}

PATTERN 20-21: Client invoices with status
  * \"Clients 10 invoices status fully paid\" → intent: invoice_list_by_client, parameters: {limit: 10, status: \"paid\"}
  * \"10 clients with paid invoices\" → intent: invoice_list_by_client, parameters: {limit: 10, status: \"paid\"}
  * \"Clients all sum status fully paid\" → intent: invoice_total_by_client, parameters: {status: \"paid\", aggregation: \"sum\"}
  * \"All clients total paid invoices\" → intent: invoice_total_by_client, parameters: {status: \"paid\", aggregation: \"sum\"}

PATTERN 22-23: Due date and invoice status
  * \"Due date client based project\" → intent: project_list, parameters: {deadline_filter: \"after_today\"}
  * \"Invoices status overdue\" → intent: invoice_list, parameters: {status: \"overdue\"}
  * \"Show me draft invoices\" → intent: invoice_list, parameters: {status: \"draft\"}
  * \"Not paid invoices\" → intent: invoice_list, parameters: {status: \"unpaid\"}
  * \"Partially paid invoices\" → intent: invoice_list, parameters: {status: \"partially_paid\"}
  * \"Fully paid invoices\" → intent: invoice_list, parameters: {status: \"paid\"}
  * \"Cancelled invoices\" → intent: invoice_list, parameters: {status: \"cancelled\"}

VARIATION EXAMPLES (Natural language):
  * \"Show me recent invoices\" = \"Recent invoices\"
  * \"I need latest 5 tasks\" = \"Latest 5 tasks\"
  * \"Give me all clients\" = \"All clients\"
  * \"What are new leads?\" = \"Status new lead\"
  * \"How many overdue invoices?\" = \"Invoices status overdue\"
  * \"Can you display recent invoices?\" = \"Recent invoices\"
  * \"I want to see latest tasks\" = \"Latest tasks\"
  * \"Please show me all projects\" = \"All projects\"
  * \"Get me the top 10 clients\" = \"Top 10 clients\"
  * \"What are the recent invoices?\" = \"Recent invoices\"

For each user question, respond with a JSON object in this exact format:
{
    \"intent\": \"invoice_count|invoice_total|invoice_list|invoice_total_by_client|invoice_list_by_client|estimate_list_by_client|proposal_list_by_client|order_list_by_client|client_count|client_list|project_count|project_list|task_info|task_list|task_list_by_client|lead_count|lead_list|lead_list_by_status|event_list|expense_total|expense_list|note_count|note_list|message_count|ticket_count|ticket_list|estimate_count|estimate_list|proposal_count|proposal_list|contract_count|contract_list|order_count|order_list|subscription_count|subscription_list|attendance_list|leave_count|leave_list|timesheet_hours|announcement_list|todo_list|file_count|unknown\",
    \"parameters\": {
        \"period\": \"this_month|this_year|last_month|overall|all\",
        \"status\": \"paid|unpaid|pending|partially_paid|overdue|draft|cancelled|credited|fully_paid|not_paid|failed|all|new|contacted|qualified|discussion|negotiation|won|lost|to_do|in_progress|done|open|completed|hold|cancelled\",
        \"entity\": \"invoice|client|project|task|lead|event|expense|note|message|ticket|estimate|proposal|contract|order|subscription\",
        \"client_name\": \"extracted client name if mentioned (e.g., Easy Padhai)\",
        \"limit\": \"number if user asks for latest/top N (e.g., 3 for latest 3, 1 for recent without number)\",
        \"assigned_to\": \"team member name if mentioned (e.g., John, Sarah)\",
        \"deadline_filter\": \"after_today|before_today|after today|before today\",
        \"project_type\": \"client_project|internal_project|client project|internal project\",
        \"source\": \"google|facebook|twitter|youtube|other\",
        \"related_to\": \"project|client|contract|expense|invoice|estimate\",
        \"aggregation\": \"sum|total|plus|add (for price/amount aggregations)\"
    },
    \"confidence\": 0.0-1.0
}

Only respond with the JSON object, no other text.";
    }
    
    /**
     * Make API request to Groq
     * @param array $messages The conversation messages
     * @param bool $is_refinement If true, uses higher temperature for more human-like responses
     */
    private function make_request($messages, $is_refinement = false) {
        // Start tracking API call
        $api_call_start = microtime(true);
        $api_key_used = null;
        $tokens_used = 0;
        
        // ============================================
        // GROQ API IS BEING HIT NOW - THIS IS THE MARKER
        // ============================================
        error_log('============================================');
        error_log('GROQ API IS BEING HIT NOW!');
        error_log('Refinement: ' . ($is_refinement ? 'yes' : 'no'));
        error_log('Model: ' . $this->model);
        error_log('API URL: ' . $this->api_url);
        error_log('Number of API keys: ' . count($this->api_keys));
        error_log('============================================');
        try {
            log_message('error', '============================================');
            log_message('error', 'GROQ API IS BEING HIT NOW!');
            log_message('error', 'Refinement: ' . ($is_refinement ? 'yes' : 'no'));
            log_message('error', 'Model: ' . $this->model);
            log_message('error', 'API URL: ' . $this->api_url);
            log_message('error', 'Number of API keys: ' . count($this->api_keys));
            log_message('error', '============================================');
        } catch (\Exception $e) {
            // Ignore log_message errors
        }
        
        // Log that we're making a request
        log_message('debug', 'Groq_api::make_request called (refinement: ' . ($is_refinement ? 'yes' : 'no') . ')');
        
        $data = array(
            'model' => $this->model,
            'messages' => $messages,
            'max_tokens' => $this->max_tokens,
            'temperature' => $is_refinement ? $this->refine_temperature : $this->temperature,
        );
        
        // Only force JSON format for intent parsing, not for refinement
        if (!$is_refinement) {
            $data['response_format'] = array('type' => 'json_object');
        }
        
        // Get available keys (exclude failed keys temporarily)
        $available_keys = array();
        foreach ($this->api_keys as $key) {
            if (!empty($key) && !in_array($key, $this->failed_keys)) {
                $available_keys[] = $key;
            }
        }
        
        // If all keys are failed, reset failed_keys and try all again
        if (empty($available_keys)) {
            error_log('Groq_api: All keys were marked as failed, resetting and trying all keys again');
            $this->failed_keys = array();
            $available_keys = array_filter($this->api_keys, function($key) {
                return !empty($key);
            });
        }
        
        if (empty($available_keys)) {
            log_message('error', 'Groq_api: No API keys available');
            return array(
                'success' => false,
                'error' => 'No API keys configured'
            );
        }
        
        // Start from current_key_index and rotate through available keys
        $max_attempts = count($available_keys);
        $start_index = $this->current_key_index % $max_attempts;
        
        log_message('debug', 'Groq_api: Trying ' . $max_attempts . ' API key(s), starting from index ' . $start_index);
        error_log('Groq_api: Available keys: ' . count($available_keys) . ', Starting from index: ' . $start_index);
        
        // Retry configuration (dynamic, no hardcoded values)
        $max_retries_per_key = 3; // Maximum retries per key with exponential backoff
        $base_delay = 1; // Base delay in seconds (1s, 2s, 4s)
        $max_delay = 10; // Maximum delay cap in seconds
        
        // Try keys starting from current index, then wrap around
        for ($i = 0; $i < $max_attempts; $i++) {
            $key_index = ($start_index + $i) % $max_attempts;
            $current_key = $available_keys[$key_index] ?? '';
            $attempt = $i;
            
            if (empty($current_key)) {
                log_message('debug', 'Groq_api: Skipping empty key at index ' . $key_index);
                continue; // Skip empty keys
            }
            
            // Mask key for logging (show only first 10 chars)
            $key_mask = substr($current_key, 0, 10) . '...';
            log_message('debug', 'Groq_api: Attempt ' . ($attempt + 1) . '/' . $max_attempts . ' with key: ' . $key_mask);
            
            // Retry loop with exponential backoff for this key
            for ($retry = 0; $retry < $max_retries_per_key; $retry++) {
                if ($retry > 0) {
                    // Exponential backoff: 1s, 2s, 4s (capped at max_delay)
                    $delay = min($base_delay * pow(2, $retry - 1), $max_delay);
                    error_log('Groq_api: Retry ' . $retry . '/' . ($max_retries_per_key - 1) . ' after ' . $delay . ' seconds');
                    sleep($delay);
                }
            
            $ch = curl_init($this->api_url);
            
            if ($ch === false) {
                log_message('error', 'Groq_api: Failed to initialize cURL');
                    if ($retry < $max_retries_per_key - 1) {
                        continue; // Retry
                    }
                if ($attempt < $max_attempts - 1) {
                        break; // Try next key
                }
                return array(
                    'success' => false,
                    'error' => 'Failed to initialize cURL'
                );
            }
            
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($data),
                CURLOPT_HTTPHEADER => array(
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $current_key
                ),
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2
            ));
            
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            
                log_message('debug', 'Groq_api: HTTP response code: ' . $http_code . ' (retry ' . $retry . ')');
            
            if ($error) {
                    log_message('error', 'Groq_api: cURL error: ' . $error . ' (retry ' . $retry . ')');
                    // Connection error - retry with backoff
                    if ($retry < $max_retries_per_key - 1) {
                        continue; // Retry this key
                    }
                    // All retries exhausted for this key, try next key
                if ($attempt < $max_attempts - 1) {
                        break; // Try next key
                }
                return array(
                    'success' => false,
                        'error' => 'Connection error after retries: ' . $error
                );
            }
            
                // Check for rate limit (429) - retry with longer backoff
                if ($http_code === 429) {
                    error_log('Groq_api: Rate limit (429) on retry ' . $retry);
                    if ($retry < $max_retries_per_key - 1) {
                        // Longer delay for rate limits
                        $rate_limit_delay = min($base_delay * pow(2, $retry) * 2, $max_delay * 2);
                        error_log('Groq_api: Rate limited, waiting ' . $rate_limit_delay . ' seconds before retry');
                        sleep($rate_limit_delay);
                        continue; // Retry this key
                    }
                    // All retries exhausted, mark key as failed and try next
                    if (!in_array($current_key, $this->failed_keys)) {
                        $this->failed_keys[] = $current_key;
                    }
                if ($attempt < $max_attempts - 1) {
                        break; // Try next key
                    }
                }
                
                // Check for authentication errors (401, 403) - don't retry, try next key
                if ($http_code === 401 || $http_code === 403) {
                    error_log('Groq_api: Key ' . ($attempt + 1) . ' failed with HTTP ' . $http_code . ' - Marking as failed and trying next key');
                    log_message('warning', 'Groq_api: Key ' . ($attempt + 1) . ' failed with HTTP ' . $http_code);
                    
                    // Mark this key as failed (expired or invalid)
                    if (!in_array($current_key, $this->failed_keys)) {
                        $this->failed_keys[] = $current_key;
                        error_log('Groq_api: Added key to failed list. Total failed keys: ' . count($this->failed_keys));
                    }
                    
                    // Try next key
                    if ($attempt < $max_attempts - 1) {
                        break; // Try next key
                }
            }
            
            if ($http_code !== 200) {
                    log_message('error', 'Groq_api: HTTP ' . $http_code . ' error. Response: ' . substr($response, 0, 200) . ' (retry ' . $retry . ')');
                    // Retry on server errors (5xx) or timeout (408)
                    if (($http_code >= 500 && $http_code < 600) || $http_code === 408) {
                        if ($retry < $max_retries_per_key - 1) {
                            continue; // Retry this key
                        }
                    }
                // Other error - try next key if available
                if ($attempt < $max_attempts - 1) {
                        break; // Try next key
                }
                return array(
                    'success' => false,
                    'error' => 'API error: HTTP ' . $http_code,
                    'response' => substr($response, 0, 500) // Limit response size
                );
            }
            
            $result = json_decode($response, true);
            
            if (!$result || !isset($result['choices'][0]['message']['content'])) {
                    log_message('error', 'Groq_api: Invalid response format. Response: ' . substr($response, 0, 200) . ' (retry ' . $retry . ')');
                    // Retry on invalid response
                    if ($retry < $max_retries_per_key - 1) {
                        continue; // Retry this key
                    }
                    // All retries exhausted, try next key
                if ($attempt < $max_attempts - 1) {
                        break; // Try next key
                }
                return array(
                    'success' => false,
                        'error' => 'Invalid response format after retries',
                    'raw_response' => substr($response, 0, 500)
                );
            }
            
                // Success! Update current key index for next time (use the actual index in api_keys array)
                $actual_index = array_search($current_key, $this->api_keys);
                if ($actual_index !== false) {
                    $this->current_key_index = $actual_index;
                } else {
                    $this->current_key_index = ($this->current_key_index + 1) % count($this->api_keys);
                }
                
                // Remove from failed keys if it was there (key might have recovered)
                if (in_array($current_key, $this->failed_keys)) {
                    $this->failed_keys = array_diff($this->failed_keys, array($current_key));
                    error_log('Groq_api: Key recovered! Removed from failed list.');
                }
                
                $key_mask = substr($current_key, 0, 10) . '...';
                log_message('debug', 'Groq_api: Success with key ' . ($attempt + 1) . ' (' . $key_mask . ') on retry ' . $retry);
                error_log('Groq_api: SUCCESS with key index ' . $actual_index . ' on retry ' . $retry . '. Current key index updated to: ' . $this->current_key_index);
            
                // Track API usage
                $api_call_time = (microtime(true) - $api_call_start) * 1000; // milliseconds
                $api_key_used = substr($current_key, 0, 20) . '...'; // Masked key for logging
                if (isset($result['usage']['total_tokens'])) {
                    $tokens_used = $result['usage']['total_tokens'];
                }
                $this->track_api_usage($api_key_used, $api_call_time, $tokens_used, $is_refinement);
            
            return array(
                'success' => true,
                'data' => $result['choices'][0]['message']['content'],
                'tokens_used' => $tokens_used ?? 0,
                'api_key_index' => $actual_index
            );
            } // End retry loop
        } // End key rotation loop
        
        // All keys failed
        error_log('Groq_api: All ' . $max_attempts . ' API keys failed. Failed keys: ' . count($this->failed_keys));
        log_message('error', 'Groq_api: All ' . $max_attempts . ' API keys failed');
        return array(
            'success' => false,
            'error' => 'All API keys failed. Please check your configuration.'
        );
    }
    
    /**
     * Parse Groq response
     */
    private function parse_response($content) {
        error_log('============================================');
        error_log('Groq_api::parse_response - Raw content: ' . substr($content, 0, 500));
        error_log('============================================');
        
        // Try to extract JSON from response (handle both single-line and multi-line JSON)
        $json_match = array();
        // First try: look for complete JSON object
        if (preg_match('/\{[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/s', $content, $json_match)) {
            $parsed = json_decode($json_match[0], true);
            if ($parsed && isset($parsed['intent'])) {
                $result = array(
                    'success' => true,
                    'intent' => $parsed['intent'],
                    'parameters' => $parsed['parameters'] ?? array(),
                    'confidence' => $parsed['confidence'] ?? 0.5
                );
                error_log('Groq_api::parse_response - SUCCESS: intent=' . $result['intent'] . ', confidence=' . $result['confidence']);
                error_log('Groq_api::parse_response - Parameters: ' . print_r($result['parameters'], true));
                
                // WARNING: If intent is "unknown" for obvious queries, log it
                if ($result['intent'] === 'unknown') {
                    error_log('WARNING: Groq returned "unknown" intent. This might indicate a prompt issue.');
                }
                
                return $result;
            }
        }
        
        // Second try: look for JSON with nested objects
        if (preg_match('/\{.*\}/s', $content, $json_match)) {
            $parsed = json_decode($json_match[0], true);
            if ($parsed && isset($parsed['intent'])) {
                $result = array(
                    'success' => true,
                    'intent' => $parsed['intent'],
                    'parameters' => $parsed['parameters'] ?? array(),
                    'confidence' => $parsed['confidence'] ?? 0.5
                );
                error_log('Groq_api::parse_response - SUCCESS (second attempt): intent=' . $result['intent']);
                return $result;
            }
        }
        
        error_log('Groq_api::parse_response - FAILED to parse JSON');
        error_log('Groq_api::parse_response - Full content: ' . $content);
        return array(
            'success' => false,
            'error' => 'Could not parse response',
            'raw_content' => substr($content, 0, 500)
        );
    }
    
    /**
     * Refine database result into conversational response using Groq
     */
    public function refine_response($user_question, $db_result, $intent, $page_info = null) {
        error_log('============================================');
        error_log('GROQ API REFINEMENT CALL - Formatting response nicely');
        error_log('Intent: ' . $intent);
        error_log('Database result length: ' . strlen($db_result));
        error_log('============================================');
        log_message('error', 'GROQ API REFINEMENT CALL - Formatting response nicely');
        
        if (empty($this->api_keys) || !is_array($this->api_keys) || count($this->api_keys) === 0) {
            // If no API keys, append page link manually
            error_log('WARNING: No API keys for refinement, using raw result');
            $result = $db_result;
            if ($page_info && !empty($page_info['url'])) {
                $result .= "\n\nPage: " . ($page_info['module'] ?? 'View') . "\n" . $page_info['url'];
            }
            return $result;
        }
        
        $system_prompt = "You are a friendly, helpful CRM assistant. Your job is to take raw database results and turn them into natural, human-like responses. 

IMPORTANT GUIDELINES:
- Sound like a real person talking, not a robot
- Be conversational and casual, but still professional
- Use natural language - avoid formal or robotic phrases
- Add personality and warmth to your responses
- Vary your responses - don't always use the same format
- If it's a list, PRESERVE the line breaks (one item per line, use \\n for new lines)
- DO NOT convert line-separated lists to comma-separated lists
- Keep lists as they are - one item per line
- Use contractions (I've, you're, we've) to sound more human
- Be friendly and helpful, like a colleague helping out
- Keep it concise (1-3 sentences max)
- Don't repeat the question back to the user
- Make it feel like a natural conversation

BOOLEAN/EXISTENCE CHECKS:
- If user asks \"Is X in Y list?\" or \"Does X exist?\" and database result shows \"total: 0\", respond with \"No\" or \"No, X is not in the list\"
- If database result shows \"total: 1\" or \"total: >0\" for existence checks, respond with \"Yes\" or \"Yes, X is in the list\"
- For count queries (\"How many...?\"), return the number naturally (e.g., \"You have 5 leads\" not \"total: 5\")

- ALWAYS append the page link at the end in this exact format:
  
Page: [Module Name]
[Full URL]

The page link will be provided separately - just append it exactly as given.";
        
        $page_link_text = "";
        if ($page_info && !empty($page_info['url'])) {
            $page_link_text = "\n\nPage: " . ($page_info['module'] ?? 'View') . "\n" . $page_info['url'];
        }
        
        $user_prompt = "User asked: {$user_question}\n\nDatabase result: {$db_result}\n\nIntent: {$intent}\n\nRespond naturally and conversationally, like a helpful colleague. Make it sound human, not robotic. Directly answer the question in a friendly, casual way. Format lists as plain text, one item per line.{$page_link_text}";
        
        $messages = array(
            array(
                'role' => 'system',
                'content' => $system_prompt
            ),
            array(
                'role' => 'user',
                'content' => $user_prompt
            )
        );
        
        $response = $this->make_request($messages, true); // true = refinement, wants natural text
        
        if ($response['success'] && isset($response['data'])) {
            // Extract the refined response
            $refined = trim($response['data']);
            
            // Remove any JSON formatting if present
            $refined = preg_replace('/^[^{]*\{[^}]*\}[^}]*$/s', '', $refined);
            $refined = trim($refined);
            
            // Remove any markdown formatting
            $refined = preg_replace('/\*\*(.*?)\*\*/', '$1', $refined); // Bold
            $refined = preg_replace('/\*(.*?)\*/', '$1', $refined); // Italic
            $refined = preg_replace('/`(.*?)`/', '$1', $refined); // Code
            
            // Clean up extra whitespace BUT preserve line breaks (\n)
            // Replace multiple spaces with single space, but keep \n
            $refined = preg_replace('/[ \t]+/', ' ', $refined);
            // Replace multiple newlines with single newline
            $refined = preg_replace('/\n{3,}/', "\n\n", $refined);
            $refined = trim($refined);
            
            // Remove common AI phrases that sound robotic
            $robotic_phrases = array(
                'Based on the data',
                'According to the database',
                'The system shows',
                'I can see that',
                'Here is the information',
                'The data indicates',
                'Based on the information',
                'According to the system'
            );
            
            foreach ($robotic_phrases as $phrase) {
                if (stripos($refined, $phrase) === 0) {
                    $refined = trim(substr($refined, strlen($phrase)));
                    // Remove leading colon, comma, or space
                    $refined = preg_replace('/^[:\s,]+/', '', $refined);
                }
            }
            
            if (!empty($refined) && strlen($refined) > 10) {
                // Ensure page link is appended if not already included
                if ($page_info && !empty($page_info['url'])) {
                    $page_link = "\n\nPage: " . ($page_info['module'] ?? 'View') . "\n" . $page_info['url'];
                    // Check if page link is already in the response
                    if (strpos($refined, $page_link) === false && strpos($refined, 'Page:') === false) {
                        $refined .= $page_link;
                    }
                }
                return $refined;
            }
        }
        
        // Fallback to raw result with page link if refinement fails
        $result = $db_result;
        if ($page_info && !empty($page_info['url'])) {
            $result .= "\n\nPage: " . ($page_info['module'] ?? 'View') . "\n" . $page_info['url'];
        }
        return $result;
    }
    
    /**
     * Track API usage (stores in session for later aggregation)
     */
    private function track_api_usage($api_key, $response_time, $tokens, $is_refinement) {
        try {
            // Store in session for aggregation
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            
            if (!isset($_SESSION['groq_api_usage'])) {
                $_SESSION['groq_api_usage'] = [];
            }
            
            $_SESSION['groq_api_usage'][] = [
                'api_key' => $api_key,
                'response_time_ms' => round($response_time, 2),
                'tokens' => $tokens,
                'is_refinement' => $is_refinement,
                'timestamp' => date('Y-m-d H:i:s')
            ];
            
            // Keep only last 100 entries
            if (count($_SESSION['groq_api_usage']) > 100) {
                $_SESSION['groq_api_usage'] = array_slice($_SESSION['groq_api_usage'], -100);
            }
            
            error_log('Groq_api: Tracked API usage - Time: ' . round($response_time, 2) . 'ms, Tokens: ' . $tokens);
        } catch (\Exception $e) {
            error_log('Groq_api: API usage tracking error: ' . $e->getMessage());
        }
    }
    }
}

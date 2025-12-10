<?php

// Minimal 4-layer agent for CRM chatbot: semantic patterns → Groq intent → Groq SQL → validation/sanity.

defined('PLUGINPATH') or exit('No direct script access allowed');

class CometAgent
{
    private $db;
    private $groqConfig;
    private $primaryModel;
    private $fallbackModel;
    private $baseUrl;
    private $apiKeys;
    private $temperature;
    private $refineTemperature;
    private $maxTokens;
    private static $currentKeyIndex = 0; // For round-robin key rotation

    public function __construct()
    {
        $this->db = \Config\Database::connect();

        $configPath = PLUGINPATH . 'crm-chatbot/Config/Groq.php';
        $this->groqConfig = file_exists($configPath) ? include $configPath : [];

        $this->apiKeys = $this->groqConfig['api_keys'] ?? [];
        $this->primaryModel = $this->groqConfig['models']['primary'] ?? 'llama-3.3-70b-versatile';
        $this->fallbackModel = $this->groqConfig['models']['fallback'] ?? 'llama-3.1-8b-instant';
        $this->baseUrl = rtrim($this->groqConfig['base_url'] ?? 'https://api.groq.com/openai/v1', '/');
        $this->temperature = $this->groqConfig['temperature'] ?? 0.1;
        $this->refineTemperature = $this->groqConfig['refine_temperature'] ?? 0.1;
        $this->maxTokens = $this->groqConfig['max_tokens'] ?? 300;
    }

    public function process_message(string $message)
    {
        $message = trim($message);
        if ($message === '') {
            return ['success' => false, 'response' => 'No message provided', 'method' => 'error'];
        }

        $this->log_terminal("=== Chatbot Request ===", 'info');
        $this->log_terminal("Query: \"$message\"", 'info');

        // Layer 1: semantic pattern match
        $patternResult = $this->semantic_router($message);
        if ($patternResult) {
            $this->log_terminal("Method: PATTERN MATCH (fast path)", 'success');
            if (!empty($patternResult['sql'])) {
                $this->log_terminal("SQL: " . $patternResult['sql'], 'info');
            }
            
            // Try LLM formatter first for intelligent response
            $intentContext = [
                'intent' => 'pattern_match',
                'table' => $patternResult['module'] ?? 'unknown',
                'filters' => []
            ];
            $formatted = $this->grok_response_formatter(
                $message,
                $patternResult['data'],
                $intentContext,
                $patternResult['sql'] ?? null
            );
            
            // Fallback to basic formatter if LLM fails
            if (!$formatted) {
                $this->log_terminal("Using fallback formatter for pattern match", 'warning');
                $formatted = $this->format_natural_response($patternResult['data'], $patternResult['module'] ?? null);
            }
            
            $this->log_terminal("Response: \"$formatted\"", 'success');
            $this->log_terminal("=== Request Complete ===", 'info');
            return [
                'success' => true,
                'response' => $formatted,
                'method' => 'pattern',
                'sql' => $patternResult['sql'] ?? null,
            ];
        }

        $this->log_terminal("Method: LLM PATH (pattern not matched)", 'warning');

        // Extract entities for Groq prompts
        $entities = $this->extract_entities($message);
        if (!empty($entities)) {
            $this->log_terminal("Extracted entities: " . json_encode($entities), 'info');
        }

        // Layer 2: Groq intent
        $this->log_terminal("Step 1: Detecting intent via Groq LLM...", 'info');
        $intent = $this->grok_intent_detector($message, $entities);
        if (!$intent || empty($intent['intent'])) {
            $this->log_terminal("ERROR: Could not determine intent", 'error');
            $this->log_terminal("=== Request Complete ===", 'info');
            return ['success' => false, 'response' => 'Could not determine intent', 'method' => 'intent'];
        }
        $this->log_terminal("Intent detected: " . $intent['intent'], 'success');
        if (!empty($intent['filters'])) {
            $this->log_terminal("Filters: " . json_encode($intent['filters']), 'info');
        }

        // Layer 3: Groq SQL generator
        $this->log_terminal("Step 2: Generating SQL via Groq LLM...", 'info');
        $sql = $this->grok_sql_generator($intent, $message, $entities);
        if (!$sql) {
            $this->log_terminal("ERROR: Could not generate SQL", 'error');
            $this->log_terminal("=== Request Complete ===", 'info');
            return ['success' => false, 'response' => 'Could not generate SQL', 'method' => 'sql_gen'];
        }
        $this->log_terminal("Generated SQL: $sql", 'info');

        // Layer 4: SQL validation + sanity
        $this->log_terminal("Step 3: Validating SQL...", 'info');
        $validated = $this->grok_sql_validator($sql);
        if (!$validated['safe']) {
            $issue = $validated['issues'][0] ?? 'unsafe';
            $this->log_terminal("ERROR: SQL validation failed - $issue", 'error');
            $this->log_terminal("=== Request Complete ===", 'info');
            return ['success' => false, 'response' => 'Generated SQL rejected: ' . $issue, 'method' => 'sql_validate'];
        }
        $finalSql = $validated['fixed_sql'] ?? $sql;
        if ($finalSql !== $sql) {
            $this->log_terminal("SQL fixed: $finalSql", 'warning');
        } else {
            $this->log_terminal("SQL validation passed", 'success');
        }

        $this->log_terminal("Step 4: Executing SQL...", 'info');
        $exec = $this->execute_sql($finalSql);
        if ($exec['error']) {
            $this->log_terminal("ERROR: SQL execution failed - " . $exec['error'], 'error');
            $this->log_terminal("=== Request Complete ===", 'info');
            return ['success' => false, 'response' => $exec['error'], 'method' => 'sql_exec'];
        }
        $this->log_terminal("SQL executed successfully. Rows returned: " . count($exec['data']), 'success');

        $this->log_terminal("Step 5: Running sanity check...", 'info');
        if (!$this->numerical_sanity_check($exec['data'], $intent['intent'])) {
            $this->log_terminal("ERROR: Sanity check failed", 'error');
            $this->log_terminal("=== Request Complete ===", 'info');
            return ['success' => false, 'response' => 'Sanity check failed', 'method' => 'sanity'];
        }
        $this->log_terminal("Sanity check passed", 'success');

        // Step 6: Format response with LLM for intelligent, natural response
        $formatted = $this->grok_response_formatter($message, $exec['data'], $intent, $finalSql);
        
        // Fallback to basic formatter if LLM fails
        if (!$formatted) {
            $this->log_terminal("Using fallback formatter", 'warning');
            $formatted = $this->format_natural_response($exec['data'], $intent['intent']);
        }
        
        $this->log_terminal("Final Response: \"$formatted\"", 'success');
        $this->log_terminal("=== Request Complete ===", 'info');
        
        return [
            'success' => true,
            'response' => $formatted,
            'method' => 'grok_sql',
            'sql' => $finalSql,
        ];
    }

    // ------------------- Layer 1: semantic patterns -------------------
    private function semantic_router(string $message)
    {
        $patterns = $this->db->table('rise_chatbot_patterns')
            ->orderBy('success_rate', 'DESC')
            ->orderBy('usage_count', 'DESC')
            ->limit(200)
            ->get()
            ->getResultArray();

        if (!$patterns) {
            return null;
        }

        foreach ($patterns as $pattern) {
            $regex = '/' . $pattern['pattern_text'] . '/i';
            if (@preg_match($regex, $message, $matches)) {
                if (!empty($matches)) {
                    $sql = $pattern['sql_template'];
                    // Replace {1}, {2}, ...
                    foreach ($matches as $idx => $val) {
                        if ($idx === 0) {
                            continue;
                        }
                        $sql = str_replace('{' . $idx . '}', $this->db->escapeString($val), $sql);
                    }

                    $validation = $this->grok_sql_validator($sql);
                    if (!$validation['safe']) {
                        continue;
                    }
                    $exec = $this->execute_sql($validation['fixed_sql'] ?? $sql);
                    if ($exec['error']) {
                        continue;
                    }
                    return [
                        'data' => $exec['data'],
                        'sql' => $validation['fixed_sql'] ?? $sql,
                        'module' => $pattern['module'] ?? null,
                    ];
                }
            }
        }
        return null;
    }

    // ------------------- Layer 2: intent detection -------------------
    private function grok_intent_detector(string $message, array $entities)
    {
        $schema = $this->schema_text();
        $prompt = "You are a CRM intent detector. Return JSON only.\n"
            . "SCHEMA: {$schema}\n"
            . "ALLOWED TABLES: projects, invoices, clients\n"
            . "FILTERS: status, client_name, project_name, period (this month|this year|last month)\n"
            . "STATUS VALUES: open, hold, completed, canceled (map spelled variants)\n"
            . "ACTIVE PROJECTS: status IN ('open', 'hold') - both are active, do NOT exclude 'hold'\n"
            . "ENTITIES: " . json_encode($entities) . "\n"
            . "QUERY: {$message}\n"
            . "PROJECT NAME EXTRACTION: Extract project names even if they contain special characters like &, :, -\n"
            . "Example: 'What is the price of Mobile Application & Web: New Features' → project_name: 'Mobile Application & Web: New Features'\n"
            . "INTENT JSON: {\"intent\":\"count|sum|avg|list|status_filter|price_lookup\",\"table\":\"projects|invoices|clients\",\"filters\":{\"status\":\"...\",\"client_name\":\"...\",\"project_name\":\"...\",\"period\":\"...\"}}\n"
            . "Examples:\n"
            . "{\"intent\":\"count\",\"table\":\"projects\",\"filters\":{\"status\":\"hold\"}}\n"
            . "{\"intent\":\"sum\",\"table\":\"invoices\",\"filters\":{\"client_name\":\"easy padhai\",\"period\":\"this year\"}}\n"
            . "{\"intent\":\"price_lookup\",\"table\":\"projects\",\"filters\":{\"project_name\":\"zalonspa website\"}}\n"
            . "{\"intent\":\"count\",\"table\":\"clients\",\"filters\":{\"status\":\"active\"}} // For active projects, use status IN ('open','hold')\n";

        $resp = $this->groq_chat([
            'model' => $this->primaryModel,
            'messages' => [
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.1,
            'max_tokens' => 200,
            'response_format' => ['type' => 'json_object'],
        ]);

        if (!$resp['success']) {
            return null;
        }
        $content = $resp['content'];
        $json = json_decode($content, true);
        return $json ?: null;
    }

    // ------------------- Layer 3: SQL generator -------------------
    private function grok_sql_generator(array $intent, string $message, array $entities)
    {
        $schema = $this->schema_text();
        $prompt = "Generate ONE SAFE SELECT SQL for this CRM. Return JSON {\"sql\":\"SELECT ...\"}.\n"
            . "SCHEMA: {$schema}\n"
            . "INTENT: " . json_encode($intent) . "\n"
            . "ENTITIES: " . json_encode($entities) . "\n"
            . "QUERY: {$message}\n"
            . "TABLE RULES:\n"
            . "- Projects table alias p; Invoices alias i; Clients alias c; Project status alias ps; Lead status alias ls; Project members alias pm\n"
            . "- Clients table has columns: id, company_name, deleted, is_lead, lead_status_id (NO client_id column)\n"
            . "- Projects table has: id, title, price, client_id, status_id, deadline, deleted\n"
            . "- Invoices table has: id, invoice_total, client_id, project_id, status, bill_date, deleted\n"
            . "- Project status table: id, title, deleted\n"
            . "- Lead status table: id, title, deleted\n"
            . "- Project members table: project_id, user_id, deleted\n"
            . "CRITICAL JOIN RULES:\n"
            . "- Projects with clients: JOIN rise_clients c ON p.client_id = c.id (NEVER c.client_id)\n"
            . "- Invoices with clients: JOIN rise_clients c ON i.client_id = c.id (NEVER c.client_id)\n"
            . "- Projects status: JOIN rise_project_status ps ON p.status_id = ps.id; filter on ps.title; ps.deleted=0\n"
            . "- Leads status: JOIN rise_lead_status ls ON c.lead_status_id = ls.id (lead_status_id is numeric, NO LOWER)\n"
            . "- Project members: JOIN rise_project_members pm ON pm.project_id = p.id\n"
            . "STATUS RULES:\n"
            . "- Do NOT use rise_projects.status for filtering; use status_id join to rise_project_status\n"
            . "- Allowed status values: open, hold, completed, canceled (match LOWER(ps.title))\n"
            . "- ACTIVE PROJECTS = status IN ('open', 'hold') - BOTH are active, include BOTH\n"
            . "- Invoice status values: 'not_paid', 'paid', 'overdue', 'pending'\n"
            . "- PAID invoices: status='paid' (check exact match)\n"
            . "- UNPAID/OVERDUE invoices: status IN ('not_paid','unpaid','overdue','pending') - all unpaid are overdue\n"
            . "FILTER RULES:\n"
            . "- Client name filter: LOWER(c.company_name) LIKE LOWER('%<client_name>%') with deleted=0 on clients\n"
            . "- Project name filter: LOWER(p.title) LIKE LOWER('%<project_name>%') with p.deleted=0 (supports special chars: &, :, -)\n"
            . "- Date filters: invoices use bill_date; projects can use deadline\n"
            . "- For 'this year' queries: MUST use YEAR(bill_date) = YEAR(CURDATE()) for invoices\n"
            . "- For 'this month' queries: MUST use YEAR(bill_date) = YEAR(CURDATE()) AND MONTH(bill_date) = MONTH(CURDATE())\n"
            . "- For 'this quarter' queries: created_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)\n"
            . "- Always include deleted=0 on all tables used\n"
            . "SAFETY RULES:\n"
            . "- SELECT only; no subqueries writing; add LIMIT 100 if missing\n"
            . "- Use allowed columns only; do not invent columns\n";

        $resp = $this->groq_chat([
            'model' => $this->primaryModel,
            'messages' => [
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.0,
            'max_tokens' => 300,
            'response_format' => ['type' => 'json_object'],
        ]);

        if (!$resp['success']) {
            return null;
        }
        $json = json_decode($resp['content'], true);
        return $json['sql'] ?? null;
    }

    // ------------------- Layer 4: SQL validation -------------------
    private function grok_sql_validator(string $sql)
    {
        $issues = [];
        $safe = true;
        $upper = strtoupper($sql);

        if (strpos($upper, 'SELECT') !== 0) {
            $issues[] = 'Only SELECT allowed';
            $safe = false;
        }

        $danger = ['INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'TRUNCATE', 'GRANT', 'REVOKE'];
        foreach ($danger as $kw) {
            if (preg_match('/\b' . $kw . '\b/i', $sql)) {
                $issues[] = 'Dangerous keyword: ' . $kw;
                $safe = false;
                break;
            }
        }

        $allowedTables = ['rise_projects', 'rise_invoices', 'rise_clients', 'rise_leads', 'rise_subscriptions', 'rise_project_status', 'rise_lead_status', 'rise_project_members'];
        $allowedColumns = [
            'rise_projects' => ['id', 'title', 'price', 'client_id', 'status_id', 'deadline', 'deleted', 'start_date', 'created_date', 'project_type'],
            'rise_invoices' => ['id', 'invoice_total', 'client_id', 'project_id', 'status', 'bill_date', 'deleted', 'recurring', 'type'],
            'rise_clients' => ['id', 'company_name', 'deleted', 'is_lead', 'lead_status_id'],
            'rise_project_status' => ['id', 'title', 'deleted'],
            'rise_lead_status' => ['id', 'title', 'deleted'],
            'rise_project_members' => ['project_id', 'user_id', 'deleted'],
        ];
        preg_match_all('/\bFROM\s+([a-z0-9_]+)/i', $sql, $fromMatches);
        preg_match_all('/\bJOIN\s+([a-z0-9_]+)/i', $sql, $joinMatches);
        $tables = array_merge($fromMatches[1] ?? [], $joinMatches[1] ?? []);
        foreach ($tables as $t) {
            if (!in_array(strtolower($t), $allowedTables, true)) {
                $issues[] = 'Unauthorized table: ' . $t;
                $safe = false;
            }
        }

        // Column allowlist per table
        preg_match_all('/\b([a-z0-9_]+)\.([a-z0-9_]+)\b/i', $sql, $colMatches, PREG_SET_ORDER);
        foreach ($colMatches as $match) {
            $tbl = strtolower($match[1]);
            $col = strtolower($match[2]);
            if (isset($allowedColumns[$tbl]) && !in_array($col, $allowedColumns[$tbl], true)) {
                $issues[] = 'Unauthorized column: ' . $tbl . '.' . $col;
                $safe = false;
            }
        }

        // Enforce limit
        if (!preg_match('/\blimit\b/i', $sql)) {
            $sql .= ' LIMIT 100';
        }

        return ['safe' => $safe, 'fixed_sql' => $sql, 'issues' => $issues];
    }

    private function numerical_sanity_check(array $data, string $intent)
    {
        if (empty($data)) {
            return true;
        }
        $row = $data[0];
        // Guard extreme counts
        if (isset($row['count']) && (!is_numeric($row['count']) || $row['count'] < 0 || $row['count'] > 10000)) {
            return false;
        }
        // Guard totals/amounts
        foreach (['total', 'price', 'amount', 'invoice_total', 'avg_amount', 'avg_budget'] as $key) {
            if (isset($row[$key])) {
                if (!is_numeric($row[$key])) {
                    return false;
                }
                if ($key === 'total' && $row[$key] < 0) {
                    return false;
                }
            }
        }
        return true;
    }

    // ------------------- Helpers -------------------
    private function execute_sql(string $sql)
    {
        try {
            $q = $this->db->query($sql);
            // Check if query failed (returns false on error)
            if ($q === false) {
                $error = $this->db->error();
                $errorMsg = !empty($error['message']) ? $error['message'] : 'SQL query failed';
                error_log('CometAgent SQL Error: ' . $errorMsg . ' | SQL: ' . $sql);
                return ['data' => [], 'error' => $errorMsg];
            }
            return ['data' => $q->getResultArray(), 'error' => null];
        } catch (\Throwable $e) {
            error_log('CometAgent SQL Exception: ' . $e->getMessage() . ' | SQL: ' . $sql);
            return ['data' => [], 'error' => $e->getMessage()];
        }
    }

    // ------------------- Layer 5: LLM Response Formatter -------------------
    private function grok_response_formatter(string $originalQuery, array $data, array $intent, ?string $sql = null)
    {
        if (empty($data)) {
            return null; // Let format_natural_response handle "No data found"
        }

        try {
            $this->log_terminal("Step 6: Formatting response via Groq LLM (70B model)...", 'info');
            $this->log_terminal("Data rows: " . count($data) . ", Intent: " . ($intent['intent'] ?? 'unknown'), 'info');
            
            $intentType = $intent['intent'] ?? 'unknown';
            $intentTable = $intent['table'] ?? 'unknown';
            $filters = $intent['filters'] ?? [];
            
            // Build context description
            $contextDesc = "User wants to know about {$intentType} for {$intentTable}";
            if (!empty($filters)) {
                $filterList = [];
                foreach ($filters as $key => $value) {
                    if (!empty($value)) {
                        $filterList[] = "{$key}: {$value}";
                    }
                }
                if (!empty($filterList)) {
                    $contextDesc .= " with filters: " . implode(", ", $filterList);
                }
            }
            
            // Format data for prompt (limit to avoid token overflow)
            $dataJson = json_encode(array_slice($data, 0, 50), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            
            $prompt = "You are a helpful CRM assistant. Convert this database query result into a natural, conversational response.\n\n"
                . "ORIGINAL USER QUERY: \"{$originalQuery}\"\n\n"
                . "DATA RETRIEVED:\n{$dataJson}\n\n"
                . "INTENT: {$intentType}\n"
                . "TABLE: {$intentTable}\n"
                . "CONTEXT: {$contextDesc}\n\n"
                . "INSTRUCTIONS:\n"
                . "- Be conversational and friendly (Hinglish mix is acceptable and natural)\n"
                . "- Include relevant context from the original query\n"
                . "- Format currency properly (₹ symbol, Indian numbering system - use commas for thousands)\n"
                . "- Explain what the numbers mean, don't just list them\n"
                . "- If multiple items, organize them naturally and clearly\n"
                . "- Keep response concise but informative (2-3 sentences maximum)\n"
                . "- Match the user's tone and style\n"
                . "- Use natural language, not technical database terms\n"
                . "- If showing counts, explain what they represent\n"
                . "- If showing totals/amounts, provide context about what period or scope\n"
                . "- If price is 0, show '₹0', NOT 'No data found'\n"
                . "- If average is NULL (no invoices found), say 'No invoices found for this client'\n\n"
                . "IMPORTANT:\n"
                . "- Use ONLY the data provided, do not invent or modify numbers\n"
                . "- Response should be in natural language only (no JSON, no code)\n"
                . "- Response should be ready to show directly to user\n\n"
                . "RESPONSE (in natural language only):";

            $resp = $this->groq_chat([
                'model' => 'llama-3.3-70b-versatile', // Always use 70B for response quality
                'messages' => [
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.4, // Balanced for naturalness
                'max_tokens' => 250,
                // No response_format - we want plain text, not JSON
            ]);

            if (!$resp['success'] || empty($resp['content'])) {
                $errorMsg = $resp['error'] ?? 'Unknown error';
                $this->log_terminal("WARNING: LLM response formatter failed - {$errorMsg}, will use fallback", 'warning');
                return null;
            }

            $formattedResponse = trim($resp['content']);
            
            // Basic validation - ensure response is not empty and looks reasonable
            if (empty($formattedResponse) || strlen($formattedResponse) < 5) {
                $this->log_terminal("WARNING: LLM response too short (length: " . strlen($formattedResponse) . "), will use fallback", 'warning');
                return null;
            }
            
            // Check if response looks like JSON (shouldn't be)
            if (strpos(trim($formattedResponse), '{') === 0 || strpos(trim($formattedResponse), '[') === 0) {
                $this->log_terminal("WARNING: LLM returned JSON instead of text, will use fallback", 'warning');
                return null;
            }
            
            $this->log_terminal("Response formatted successfully via LLM (length: " . strlen($formattedResponse) . " chars)", 'success');
            return $formattedResponse;
            
        } catch (\Throwable $e) {
            $this->log_terminal("ERROR: Exception in response formatter: " . $e->getMessage() . " | File: " . basename($e->getFile()) . " | Line: " . $e->getLine(), 'error');
            $this->log_terminal("ERROR: Stack trace: " . substr($e->getTraceAsString(), 0, 500), 'error');
            return null;
        }
    }

    private function format_natural_response(array $data, ?string $context = null)
    {
        if (empty($data)) {
            return 'No data found.';
        }
        
        // FIXED: Handle price 0 case - show ₹0 instead of "No data found"
        if (count($data) === 1 && isset($data[0]['price']) && $data[0]['price'] == 0) {
            return '₹0';
        }
        
        // Single row, single value -> make it natural
        if (count($data) === 1 && count($data[0]) === 1) {
            $val = reset($data[0]);
            $key = array_key_first($data[0]);
            $isMoney = in_array($key, ['total', 'price', 'amount', 'invoice_total', 'avg_amount', 'avg_budget', 'total_revenue', 'total_amount']);
            if ($isMoney && is_numeric($val)) {
                return ($context ? ucfirst($context) . ': ' : '') . '₹' . number_format((float)$val, 2);
            }
            if ($key === 'count' && is_numeric($val)) {
                $label = $context ? $context : 'items';
                return $val . ' ' . $label;
            }
            return ucfirst($key) . ': ' . $val;
        }
        
        // Multi-row sum/total queries - calculate total and format naturally
        $firstRow = $data[0];
        $sumKeys = ['total', 'total_revenue', 'total_amount', 'amount', 'invoice_total', 'price', 'sum'];
        
        foreach ($sumKeys as $sumKey) {
            if (isset($firstRow[$sumKey])) {
                $total = 0;
                $count = 0;
                foreach ($data as $row) {
                    if (isset($row[$sumKey]) && is_numeric($row[$sumKey])) {
                        $total += (float)$row[$sumKey];
                        $count++;
                    }
                }
                if ($count > 0) {
                    $formattedTotal = '₹' . number_format($total, 2);
                    if ($count === 1) {
                        return "Total: {$formattedTotal}";
                    } else {
                        return "Total from {$count} items: {$formattedTotal}";
                    }
                }
            }
        }
        
        // Lists and table-ish results
        if (isset($firstRow['name'])) {
            $list = array_column($data, 'name');
            return "Results:\n" . implode("\n", $list);
        }
        if (isset($firstRow['title']) && !isset($firstRow['price'])) {
            $list = array_column($data, 'title');
            return "Results:\n" . implode("\n", $list);
        }
        // If title and price both exist
        if (isset($firstRow['title']) && isset($firstRow['price'])) {
            $result = [];
            foreach ($data as $row) {
                $price = isset($row['price']) && is_numeric($row['price']) ? '₹' . number_format((float)$row['price'], 2) : $row['price'];
                $result[] = $row['title'] . ': ' . $price;
            }
            return implode("\n", $result);
        }
        
        // For other multi-column data, format as readable list
        if (count($data) <= 10) {
            $result = [];
            foreach ($data as $idx => $row) {
                $rowParts = [];
                foreach ($row as $key => $val) {
                    if (is_numeric($val) && in_array($key, ['total', 'amount', 'price', 'invoice_total', 'total_revenue'])) {
                        $rowParts[] = ucfirst($key) . ': ₹' . number_format((float)$val, 2);
                    } else {
                        $rowParts[] = ucfirst($key) . ': ' . $val;
                    }
                }
                $result[] = ($idx + 1) . '. ' . implode(', ', $rowParts);
            }
            return implode("\n", $result);
        }
        
        // Fallback for very large datasets - show summary
        return "Found " . count($data) . " results. Please refine your query for detailed view.";
    }

    private function extract_entities(string $message)
    {
        $entities = [];
        // Quoted phrases
        if (preg_match_all('/"([^"]+)"/', $message, $m)) {
            $entities = array_merge($entities, $m[1]);
        }
        // Project name extraction - improved to handle special characters (&, :, etc.)
        // Pattern: "price of X", "cost of X", "price of the X project"
        if (preg_match_all('/(?:price|cost|budget|value)\\s+(?:of|for)\\s+(?:the\\s+)?(?:project\\s+)?([A-Za-z0-9][A-Za-z0-9\\s\\.\\-\\&:]+?)(?:\\s+project)?/i', $message, $projMatches)) {
            foreach ($projMatches[1] as $projName) {
                $projName = trim($projName);
                if (strlen($projName) >= 2) {
                    $entities[] = $projName;
                }
            }
        }
        // Multi-word phrases (case-insensitive), 2+ words - improved to support special chars
        if (preg_match_all('/([A-Za-z0-9][A-Za-z0-9\\.\\-\\&:]*\\s+[A-Za-z0-9][A-Za-z0-9\\.\\-\\&:]*(?:\\s+[A-Za-z0-9][A-Za-z0-9\\.\\-\\&:]*)*)/', $message, $m2)) {
            foreach ($m2[1] as $phrase) {
                if (str_word_count($phrase) >= 2) {
                    $entities[] = trim($phrase);
                }
            }
        }
        return array_values(array_unique($entities));
    }

    private function schema_text()
    {
        return 'rise_projects(title,price,status,status_id,client_id,deleted), '
            . 'rise_clients(company_name,deleted,is_lead,lead_status_id), '
            . 'rise_invoices(invoice_total,client_id,status,deleted,bill_date), '
            . 'rise_project_status(id,title,deleted), '
            . 'rise_lead_status(id,title,deleted), '
            . 'rise_project_members(project_id,user_id,deleted)';
    }

    private function log_terminal(string $message, string $type = 'info')
    {
        $timestamp = date('Y-m-d H:i:s');
        $prefix = "[$timestamp] [Groq API]";
        
        // Color codes for terminal (if CLI mode)
        $colors = [
            'success' => "\033[32m", // Green
            'error' => "\033[31m",   // Red
            'warning' => "\033[33m", // Yellow
            'info' => "\033[36m",    // Cyan
            'reset' => "\033[0m"     // Reset
        ];
        
        $formattedMsg = $prefix . ' ' . $message;
        
        // If CLI mode, output to terminal with colors
        if (function_exists('is_cli') && is_cli()) {
            $color = $colors[$type] ?? $colors['info'];
            fwrite(STDERR, $color . $formattedMsg . $colors['reset'] . "\n");
        }
        
        // Always log to error_log (for web mode and file logs)
        error_log($formattedMsg);
    }

    private function groq_chat(array $payload)
    {
        if (empty($this->apiKeys)) {
            $this->log_terminal("ERROR: No API keys configured", 'error');
            return ['success' => false, 'content' => null, 'error' => 'No API keys configured'];
        }

        $url = $this->baseUrl . '/chat/completions';
        
        // Support model override in payload (for response formatter using 70B always)
        $modelToUse = $payload['model'] ?? $this->primaryModel;
        $payload['model'] = $modelToUse;
        $payload['temperature'] = $payload['temperature'] ?? $this->temperature;
        $payload['max_tokens'] = $payload['max_tokens'] ?? $this->maxTokens;

        $numKeys = count($this->apiKeys);
        $startIndex = self::$currentKeyIndex;
        $maxAttempts = min($numKeys, 10); // Try max 10 keys or all available keys
        
        $this->log_terminal("Starting API call with $numKeys available keys (max attempts: $maxAttempts)", 'info');
        
        // Retryable HTTP codes: 429 (rate limit), 401 (auth), 500-599 (server errors)
        $retryableCodes = [429, 401, 500, 502, 503, 504];
        
        $startTime = microtime(true);
        
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $keyIndex = (self::$currentKeyIndex + $attempt) % $numKeys;
            $key = $this->apiKeys[$keyIndex];
            
            $this->log_terminal("Attempt " . ($attempt + 1) . ": Using API key #" . ($keyIndex + 1) . " of $numKeys", 'info');
            
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $key,
                ],
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_TIMEOUT => 20,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            // Success case
            if (!$err && $httpCode === 200) {
                $json = json_decode($response, true);
                $content = $json['choices'][0]['message']['content'] ?? null;
                if ($content) {
                    $responseTime = round((microtime(true) - $startTime) * 1000, 2);
                    // Update current key index for next request (round-robin)
                    self::$currentKeyIndex = ($keyIndex + 1) % $numKeys;
                    $this->log_terminal("SUCCESS: Key #" . ($keyIndex + 1) . " worked! Response time: {$responseTime}ms. Next request will use key #" . (self::$currentKeyIndex + 1), 'success');
                    return ['success' => true, 'content' => $content, 'error' => null];
                } else {
                    $this->log_terminal("Key #" . ($keyIndex + 1) . " returned 200 but no content in response", 'warning');
                }
            }

            // Check if error is retryable
            $isRetryable = in_array($httpCode, $retryableCodes) || ($httpCode >= 500 && $httpCode < 600);
            
            $errorMsg = $err ?: ('HTTP ' . $httpCode);
            
            if ($isRetryable && $attempt < $maxAttempts - 1) {
                // Log and try next key
                $this->log_terminal("FAILED: Key #" . ($keyIndex + 1) . " failed with $errorMsg (retryable). Trying next key...", 'warning');
                continue;
            } else {
                // Non-retryable error or last attempt
                if ($attempt < $maxAttempts - 1) {
                    $this->log_terminal("FAILED: Key #" . ($keyIndex + 1) . " failed with $errorMsg (non-retryable). Trying next key...", 'warning');
                    continue;
                } else {
                    // Last attempt failed
                    $this->log_terminal("FAILED: Key #" . ($keyIndex + 1) . " failed with $errorMsg. All keys exhausted!", 'error');
                    // Move to next key for next request
                    self::$currentKeyIndex = ($keyIndex + 1) % $numKeys;
                    return ['success' => false, 'content' => null, 'error' => $errorMsg];
                }
            }
        }

        // Should not reach here, but safety fallback
        $this->log_terminal("ERROR: All $maxAttempts attempts failed. No response received.", 'error');
        return ['success' => false, 'content' => null, 'error' => 'All API keys failed'];
    }
}


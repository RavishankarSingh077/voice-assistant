<?php
/**
 * Seed Initial Patterns for Chatbot
 * This script populates the rise_chatbot_patterns table with common query patterns
 */

// Load database config
// Script is in plugins/crm-chatbot/install/, need to go to project root
$config_file = __DIR__ . '/../../../app/Config/Database.php';
if (!file_exists($config_file)) {
    die("Error: Database config file not found at: $config_file\n");
}

$config_content = file_get_contents($config_file);
preg_match("/'hostname'\s*=>\s*'([^']+)'/", $config_content, $hostname_match);
preg_match("/'username'\s*=>\s*'([^']+)'/", $config_content, $username_match);
preg_match("/'password'\s*=>\s*'([^']*)'/", $config_content, $password_match);
preg_match("/'database'\s*=>\s*'([^']+)'/", $config_content, $database_match);
preg_match("/'DBPrefix'\s*=>\s*'([^']*)'/", $config_content, $prefix_match);

$hostname = $hostname_match[1] ?? 'localhost';
$username = $username_match[1] ?? 'root';
$password = $password_match[1] ?? '';
$database = $database_match[1] ?? '';
$prefix = $prefix_match[1] ?? 'rise_';

if (empty($database)) {
    die("Error: Could not extract database name from config\n");
}

// Connect to database
$conn = new mysqli($hostname, $username, $password, $database);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error . "\n");
}

echo "Connected to database: $database\n";
echo "Prefix: $prefix\n\n";

// Define initial patterns
$patterns = [
    // Client queries
    [
        'pattern_text' => 'how many client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 0',
        'module' => 'clients',
        'parameters' => []
    ],
    [
        'pattern_text' => 'show client',
        'sql_template' => 'SELECT id, company_name FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 0 ORDER BY company_name ASC LIMIT 100',
        'module' => 'clients',
        'parameters' => []
    ],
    
    // Lead queries
    [
        'pattern_text' => 'how many lead',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 1',
        'module' => 'leads',
        'parameters' => []
    ],
    [
        'pattern_text' => 'show lead',
        'sql_template' => 'SELECT id, company_name, email, phone FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 1 ORDER BY company_name ASC LIMIT 100',
        'module' => 'leads',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many lead status {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'lead_status ls ON c.lead_status_id = ls.id WHERE c.deleted = 0 AND c.is_lead = 1 AND ls.deleted = 0 AND LOWER(ls.title) LIKE \'%{status}%\'',
        'module' => 'leads',
        'parameters' => ['status']
    ],
    
    // Project queries
    [
        'pattern_text' => 'how many project',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0',
        'module' => 'projects',
        'parameters' => []
    ],
    [
        'pattern_text' => 'show project',
        'sql_template' => 'SELECT id, title FROM ' . $prefix . 'projects WHERE deleted = 0 ORDER BY title ASC LIMIT 100',
        'module' => 'projects',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many project for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many projects for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many projects for {client_name} client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many projects we have for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many projects we have for {client_name} client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many project {client_name} has',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many project {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'show project {client_name}',
        'sql_template' => 'SELECT p.id, p.title FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' ORDER BY p.title ASC LIMIT 100',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'list project {client_name}',
        'sql_template' => 'SELECT p.id, p.title FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' ORDER BY p.title ASC LIMIT 100',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'show project for {client_name}',
        'sql_template' => 'SELECT p.id, p.title FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' ORDER BY p.title ASC LIMIT 100',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many project status {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\'',
        'module' => 'projects',
        'parameters' => ['status']
    ],
    [
        'pattern_text' => 'how many project {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\'',
        'module' => 'projects',
        'parameters' => ['status']
    ],
    
    // Invoice queries
    [
        'pattern_text' => 'how many invoice',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice this month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(CURDATE()) AND MONTH(bill_date) = MONTH(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice this year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many invoice {client_name} has',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'show invoice for {client_name}',
        'sql_template' => 'SELECT i.id, i.display_id, i.invoice_total, i.bill_date FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' ORDER BY i.bill_date DESC LIMIT 100',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'sum invoice for {client_name}',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    
    // Task queries
    [
        'pattern_text' => 'how many task',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'tasks WHERE deleted = 0',
        'module' => 'tasks',
        'parameters' => []
    ],
    [
        'pattern_text' => 'show task',
        'sql_template' => 'SELECT id, title FROM ' . $prefix . 'tasks WHERE deleted = 0 ORDER BY title ASC LIMIT 100',
        'module' => 'tasks',
        'parameters' => []
    ],
    
    // Client existence check
    [
        'pattern_text' => 'is {client_name} in client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 0 AND LOWER(company_name) LIKE \'%{client_name}%\'',
        'module' => 'clients',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'is there {client_name} in client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 0 AND LOWER(company_name) LIKE \'%{client_name}%\'',
        'module' => 'clients',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'is {client_name} client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 0 AND LOWER(company_name) LIKE \'%{client_name}%\'',
        'module' => 'clients',
        'parameters' => ['client_name']
    ],
];

$inserted = 0;
$updated = 0;
$skipped = 0;

foreach ($patterns as $pattern) {
    $pattern_hash = md5($pattern['pattern_text']);
    $parameters_json = json_encode($pattern['parameters']);
    
    // Check if pattern already exists
    $check_sql = "SELECT id FROM {$prefix}chatbot_patterns WHERE pattern_hash = ?";
    $stmt = $conn->prepare($check_sql);
    $stmt->bind_param("s", $pattern_hash);
    $stmt->execute();
    $result = $stmt->get_result();
    $existing = $result->fetch_assoc();
    $stmt->close();
    
    if ($existing) {
        // Update existing pattern
        $update_sql = "UPDATE {$prefix}chatbot_patterns SET 
            sql_template = ?,
            module = ?,
            parameters_extracted = ?,
            last_used = NOW()
            WHERE pattern_hash = ?";
        $stmt = $conn->prepare($update_sql);
        $stmt->bind_param("ssss", 
            $pattern['sql_template'],
            $pattern['module'],
            $parameters_json,
            $pattern_hash
        );
        
        if ($stmt->execute()) {
            $updated++;
            echo "✓ Updated pattern: {$pattern['pattern_text']}\n";
        } else {
            $skipped++;
            echo "✗ Failed to update pattern: {$pattern['pattern_text']} - " . $stmt->error . "\n";
        }
        $stmt->close();
    } else {
        // Insert new pattern
        $insert_sql = "INSERT INTO {$prefix}chatbot_patterns 
            (pattern_hash, pattern_text, sql_template, success_rate, usage_count, module, parameters_extracted, last_used) 
            VALUES (?, ?, ?, 1.00, 0, ?, ?, NOW())";
        $stmt = $conn->prepare($insert_sql);
        $stmt->bind_param("sssss",
            $pattern_hash,
            $pattern['pattern_text'],
            $pattern['sql_template'],
            $pattern['module'],
            $parameters_json
        );
        
        if ($stmt->execute()) {
            $inserted++;
            echo "✓ Inserted pattern: {$pattern['pattern_text']}\n";
        } else {
            $skipped++;
            echo "✗ Failed to insert pattern: {$pattern['pattern_text']} - " . $stmt->error . "\n";
        }
        $stmt->close();
    }
}

echo "\n";
echo "========================================\n";
echo "Summary:\n";
echo "  Inserted: $inserted\n";
echo "  Updated: $updated\n";
echo "  Skipped: $skipped\n";
echo "  Total patterns: " . count($patterns) . "\n";
echo "========================================\n";

$conn->close();
echo "\nDone!\n";
?>


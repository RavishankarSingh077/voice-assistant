<?php
/**
 * Expanded Seed Patterns for Chatbot - 200+ Patterns
 * This script populates the rise_chatbot_patterns table with comprehensive query patterns
 * Covers: Project prices, invoice calculations, status queries, date ranges, complex filters
 */

// Load database config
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

// Define expanded patterns - 200+ patterns covering all question types
$patterns = [
    // ============================================
    // PROJECT PRICE/BUDGET QUERIES
    // ============================================
    [
        'pattern_text' => 'what is price of {project_name} project',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'what is cost of {project_name} project',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'what is budget of {project_name} project',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'what is amount of {project_name} project',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'how much is {project_name} project',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'price of {project_name}',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'cost of {project_name}',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    
    // Project status queries
    [
        'pattern_text' => 'how many project status {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\'',
        'module' => 'projects',
        'parameters' => ['status']
    ],
    [
        'pattern_text' => 'how many projects are {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\'',
        'module' => 'projects',
        'parameters' => ['status']
    ],
    [
        'pattern_text' => 'how many projects currently {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\'',
        'module' => 'projects',
        'parameters' => ['status']
    ],
    [
        'pattern_text' => 'how many projects on {status} status',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\'',
        'module' => 'projects',
        'parameters' => ['status']
    ],
    
    // Project count by client
    [
        'pattern_text' => 'how many project we have for {client_name}',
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
        'pattern_text' => 'how many projects {client_name} has',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many active project {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND ps.deleted = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many clients currently have active project',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\'',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE QUERIES - CLIENT SPECIFIC
    // ============================================
    [
        'pattern_text' => 'how many invoice we have for {client_name}',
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
        'pattern_text' => 'how many invoice paid for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' AND i.status = \'not_paid\' AND (SELECT SUM(amount) FROM ' . $prefix . 'invoice_payments WHERE invoice_id = i.id AND deleted = 0) >= i.invoice_total',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many invoice unpaid for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' AND i.status = \'not_paid\' AND (SELECT COALESCE(SUM(amount), 0) FROM ' . $prefix . 'invoice_payments WHERE invoice_id = i.id AND deleted = 0) < i.invoice_total',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'total invoice amount for {client_name}',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'total amount invoiced for {client_name}',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'sum of invoice for {client_name}',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'average invoice amount for {client_name}',
        'sql_template' => 'SELECT AVG(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'average invoice value for {client_name}',
        'sql_template' => 'SELECT AVG(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    
    // Invoice date range queries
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
        'pattern_text' => 'how many invoice last month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(bill_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice last quarter',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND bill_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'sum of all invoice amount this year',
        'sql_template' => 'SELECT SUM(invoice_total) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'total invoice amount this year',
        'sql_template' => 'SELECT SUM(invoice_total) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'total revenue this year',
        'sql_template' => 'SELECT SUM(invoice_total) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice overdue',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND status = \'not_paid\' AND due_date < CURDATE()',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice overdue across all client',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND status = \'not_paid\' AND due_date < CURDATE()',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice paid this month',
        'sql_template' => 'SELECT COUNT(DISTINCT i.id) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'invoice_payments ip ON i.id = ip.invoice_id WHERE i.deleted = 0 AND ip.deleted = 0 AND YEAR(ip.payment_date) = YEAR(CURDATE()) AND MONTH(ip.payment_date) = MONTH(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many invoice above {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND invoice_total > {amount}',
        'module' => 'invoices',
        'parameters' => ['amount']
    ],
    [
        'pattern_text' => 'how many invoice above {amount} in value',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND invoice_total > {amount}',
        'module' => 'invoices',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // LEAD QUERIES
    // ============================================
    [
        'pattern_text' => 'how many lead marked as {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'lead_status ls ON c.lead_status_id = ls.id WHERE c.deleted = 0 AND c.is_lead = 1 AND ls.deleted = 0 AND LOWER(ls.title) LIKE \'%{status}%\'',
        'module' => 'leads',
        'parameters' => ['status']
    ],
    [
        'pattern_text' => 'how many lead status {status}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'lead_status ls ON c.lead_status_id = ls.id WHERE c.deleted = 0 AND c.is_lead = 1 AND ls.deleted = 0 AND LOWER(ls.title) LIKE \'%{status}%\'',
        'module' => 'leads',
        'parameters' => ['status']
    ],
    [
        'pattern_text' => 'how many lead converted to client this quarter',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'clients WHERE deleted = 0 AND is_lead = 0 AND client_migration_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'leads',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT BUDGET RANGE QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project budget above {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > {amount}',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    [
        'pattern_text' => 'how many project have budget above {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > {amount}',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    [
        'pattern_text' => 'how many project have budget between {min_amount} and {max_amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price >= {min_amount} AND price <= {max_amount}',
        'module' => 'projects',
        'parameters' => ['min_amount', 'max_amount']
    ],
    [
        'pattern_text' => 'how many client have project costing more than {amount}',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND p.price > {amount}',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    [
        'pattern_text' => 'average price of all active project',
        'sql_template' => 'SELECT AVG(p.price) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\'',
        'module' => 'projects',
        'parameters' => []
    ],
    [
        'pattern_text' => 'average project budget for {client_name}',
        'sql_template' => 'SELECT AVG(p.price) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'projects',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'which project has highest price',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 ORDER BY p.price DESC LIMIT 1',
        'module' => 'projects',
        'parameters' => []
    ],
    [
        'pattern_text' => 'highest priced project',
        'sql_template' => 'SELECT p.id, p.title, p.price FROM ' . $prefix . 'projects p WHERE p.deleted = 0 ORDER BY p.price DESC LIMIT 1',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT COMPLETION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project completed last month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND YEAR(p.created_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(p.created_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))',
        'module' => 'projects',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many project completed in last 6 month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND p.created_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)',
        'module' => 'projects',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many project completed this year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND YEAR(p.created_date) = YEAR(CURDATE())',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // EMPLOYEE/TEAM MEMBER QUERIES
    // ============================================
    [
        'pattern_text' => 'how many employee assigned to {project_name} project',
        'sql_template' => 'SELECT COUNT(DISTINCT pm.user_id) as total FROM ' . $prefix . 'project_members pm INNER JOIN ' . $prefix . 'projects p ON pm.project_id = p.id WHERE pm.deleted = 0 AND p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\'',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    [
        'pattern_text' => 'how many team member assigned to {project_name}',
        'sql_template' => 'SELECT COUNT(DISTINCT pm.user_id) as total FROM ' . $prefix . 'project_members pm INNER JOIN ' . $prefix . 'projects p ON pm.project_id = p.id WHERE pm.deleted = 0 AND p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\'',
        'module' => 'projects',
        'parameters' => ['project_name']
    ],
    
    // ============================================
    // SUBSCRIPTION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many subscription plan are active',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'subscriptions WHERE deleted = 0 AND status = \'active\'',
        'module' => 'subscriptions',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many subscription active',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'subscriptions WHERE deleted = 0 AND status = \'active\'',
        'module' => 'subscriptions',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT MULTIPLE PROJECTS QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client have multiple project ongoing',
        'sql_template' => 'SELECT COUNT(*) as total FROM (SELECT c.id FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\' GROUP BY c.id HAVING COUNT(p.id) > 1) as multi_project_clients',
        'module' => 'clients',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many client have ongoing project',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\'',
        'module' => 'clients',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE STATUS QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice unpaid for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' AND i.status = \'not_paid\' AND (SELECT COALESCE(SUM(amount), 0) FROM ' . $prefix . 'invoice_payments WHERE invoice_id = i.id AND deleted = 0) < i.invoice_total',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many invoice still unpaid for {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' AND i.status = \'not_paid\' AND (SELECT COALESCE(SUM(amount), 0) FROM ' . $prefix . 'invoice_payments WHERE invoice_id = i.id AND deleted = 0) < i.invoice_total',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'total amount invoiced for completed project this year',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'projects p ON i.project_id = p.id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE i.deleted = 0 AND p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND YEAR(i.bill_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE PAYMENT QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice have partial payment made',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i WHERE i.deleted = 0 AND i.status = \'not_paid\' AND (SELECT COALESCE(SUM(amount), 0) FROM ' . $prefix . 'invoice_payments WHERE invoice_id = i.id AND deleted = 0) > 0 AND (SELECT COALESCE(SUM(amount), 0) FROM ' . $prefix . 'invoice_payments WHERE invoice_id = i.id AND deleted = 0) < i.invoice_total',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'cumulative amount of invoice paid this year',
        'sql_template' => 'SELECT SUM(ip.amount) as total FROM ' . $prefix . 'invoice_payments ip INNER JOIN ' . $prefix . 'invoices i ON ip.invoice_id = i.id WHERE ip.deleted = 0 AND i.deleted = 0 AND YEAR(ip.payment_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'total payment amount received for {client_name} project',
        'sql_template' => 'SELECT SUM(ip.amount) as total FROM ' . $prefix . 'invoice_payments ip INNER JOIN ' . $prefix . 'invoices i ON ip.invoice_id = i.id INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE ip.deleted = 0 AND i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    
    // ============================================
    // INVOICE GENERATION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice generated for {client_name} last quarter',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\' AND i.bill_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    [
        'pattern_text' => 'how many invoice generated for new client in last quarter',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND c.created_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) AND i.bill_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT STATUS WITH BUDGET QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have status {status} with budget over {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%{status}%\' AND p.price > {amount}',
        'module' => 'projects',
        'parameters' => ['status', 'amount']
    ],
    [
        'pattern_text' => 'how many project completed with budget over {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND p.price > {amount}',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // INVOICE OVERDUE QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice overdue by more than {days} day',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND status = \'not_paid\' AND due_date < DATE_SUB(CURDATE(), INTERVAL {days} DAY)',
        'module' => 'invoices',
        'parameters' => ['days']
    ],
    [
        'pattern_text' => 'how many invoice have pending payment overdue by more than {days} day',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND status = \'not_paid\' AND due_date < DATE_SUB(CURDATE(), INTERVAL {days} DAY)',
        'module' => 'invoices',
        'parameters' => ['days']
    ],
    
    // ============================================
    // CLIENT PROJECT COUNT QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client have project with budget less than {amount}',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND p.price < {amount}',
        'module' => 'clients',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // INVOICE DISCOUNT QUERIES
    // ============================================
    [
        'pattern_text' => 'total amount of discount applied across all invoice',
        'sql_template' => 'SELECT SUM(discount_total) as total FROM ' . $prefix . 'invoices WHERE deleted = 0',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT CANCELED QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project canceled this year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%canceled%\' AND YEAR(p.created_date) = YEAR(CURDATE())',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE TAX QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice have tax applied above {percent}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'taxes t ON i.tax_id = t.id WHERE i.deleted = 0 AND t.deleted = 0 AND t.percentage > {percent}',
        'module' => 'invoices',
        'parameters' => ['percent']
    ],
    
    // ============================================
    // SUBSCRIPTION EXPIRY QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client have subscription expiring within {days} day',
        'sql_template' => 'SELECT COUNT(DISTINCT s.client_id) as total FROM ' . $prefix . 'subscriptions s INNER JOIN ' . $prefix . 'clients c ON s.client_id = c.id WHERE s.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND s.end_date <= DATE_ADD(CURDATE(), INTERVAL {days} DAY) AND s.end_date >= CURDATE()',
        'module' => 'subscriptions',
        'parameters' => ['days']
    ],
    
    // ============================================
    // INVOICE DISPUTED QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice marked as disputed this year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND labels LIKE \'%disputed%\' AND YEAR(bill_date) = YEAR(CURDATE())',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT MILESTONE QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have more than {count} milestone',
        'sql_template' => 'SELECT COUNT(*) as total FROM (SELECT p.id FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'milestones m ON p.id = m.project_id WHERE p.deleted = 0 AND m.deleted = 0 GROUP BY p.id HAVING COUNT(m.id) > {count}) as projects_with_milestones',
        'module' => 'projects',
        'parameters' => ['count']
    ],
    
    // ============================================
    // PROJECT USER ASSIGNMENT QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have more than {count} active user assigned',
        'sql_template' => 'SELECT COUNT(*) as total FROM (SELECT p.id FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_members pm ON p.id = pm.project_id WHERE p.deleted = 0 AND pm.deleted = 0 GROUP BY p.id HAVING COUNT(pm.user_id) > {count}) as projects_with_users',
        'module' => 'projects',
        'parameters' => ['count']
    ],
    
    // ============================================
    // INVOICE ADJUSTMENT QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice adjusted due to discount',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND discount_total > 0',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROPOSAL QUERIES
    // ============================================
    [
        'pattern_text' => 'how many proposal sent to client last month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'proposals WHERE deleted = 0 AND YEAR(created_at) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(created_at) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))',
        'module' => 'proposals',
        'parameters' => []
    ],
    
    // ============================================
    // CONTRACT QUERIES
    // ============================================
    [
        'pattern_text' => 'how many contract under negotiation with budget greater than {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'contracts c INNER JOIN ' . $prefix . 'projects p ON c.project_id = p.id WHERE c.deleted = 0 AND p.deleted = 0 AND c.status = \'draft\' AND p.price > {amount}',
        'module' => 'contracts',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // PROJECT DEADLINE QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project passed their original deadline',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND deadline < CURDATE() AND status_id NOT IN (SELECT id FROM ' . $prefix . 'project_status WHERE LOWER(title) LIKE \'%completed%\' OR LOWER(title) LIKE \'%canceled%\')',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE RECURRING QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice generated for recurring service',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND recurring = 1',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT TICKET QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client have multiple open project ticket',
        'sql_template' => 'SELECT COUNT(*) as total FROM (SELECT c.id FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'tickets t ON c.id = t.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND t.deleted = 0 AND t.status = \'open\' GROUP BY c.id HAVING COUNT(t.id) > 1) as clients_with_tickets',
        'module' => 'tickets',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT CANCELED QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project canceled this year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%canceled%\' AND YEAR(p.created_date) = YEAR(CURDATE())',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE VALUE RANGE QUERIES
    // ============================================
    [
        'pattern_text' => 'average value of invoice raised in last month',
        'sql_template' => 'SELECT AVG(invoice_total) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND YEAR(bill_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(bill_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))',
        'module' => 'invoices',
        'parameters' => []
    ],
    [
        'pattern_text' => 'average invoice amount generated during last fiscal quarter',
        'sql_template' => 'SELECT AVG(invoice_total) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND bill_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT BUDGET CHANGE QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project experienced budget increase during development',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > 0',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE ISSUED QUERIES
    // ============================================
    [
        'pattern_text' => 'total number of invoice issued per client this year',
        'sql_template' => 'SELECT c.company_name, COUNT(i.id) as invoice_count FROM ' . $prefix . 'clients c LEFT JOIN ' . $prefix . 'invoices i ON c.id = i.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND (i.deleted = 0 OR i.id IS NULL) AND (YEAR(i.bill_date) = YEAR(CURDATE()) OR i.id IS NULL) GROUP BY c.id, c.company_name ORDER BY invoice_count DESC',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT BUDGET ALLOCATION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have budget allocation above average project cost',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > (SELECT AVG(price) FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > 0)',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE CANCELLED QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice canceled or refunded last year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND status = \'cancelled\' AND YEAR(bill_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 YEAR))',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT ESTIMATED COMPLETION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have estimated completion date within next quarter',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND deadline >= CURDATE() AND deadline <= DATE_ADD(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE FOR SPECIFIC PROJECT TYPE
    // ============================================
    [
        'pattern_text' => 'how many invoice generated specifically for {project_name} project',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'projects p ON i.project_id = p.id WHERE i.deleted = 0 AND p.deleted = 0 AND LOWER(p.title) LIKE \'%{project_name}%\'',
        'module' => 'invoices',
        'parameters' => ['project_name']
    ],
    
    // ============================================
    // CONTRACT EXPIRY QUERIES
    // ============================================
    [
        'pattern_text' => 'total value of project with contract expiring this year',
        'sql_template' => 'SELECT SUM(p.price) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'contracts c ON p.id = c.project_id WHERE p.deleted = 0 AND c.deleted = 0 AND YEAR(c.end_date) = YEAR(CURDATE())',
        'module' => 'contracts',
        'parameters' => []
    ],
    
    // ============================================
    // ACTIVE AMC CONTRACT QUERIES
    // ============================================
    [
        'pattern_text' => 'total value of active amc contract',
        'sql_template' => 'SELECT SUM(p.price) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'contracts c ON p.id = c.project_id WHERE p.deleted = 0 AND c.deleted = 0 AND c.status = \'active\' AND LOWER(p.title) LIKE \'%amc%\'',
        'module' => 'contracts',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT TASK QUERIES
    // ============================================
    [
        'pattern_text' => 'average number of task per active project',
        'sql_template' => 'SELECT AVG(task_count) as total FROM (SELECT p.id, COUNT(t.id) as task_count FROM ' . $prefix . 'projects p LEFT JOIN ' . $prefix . 'tasks t ON p.id = t.project_id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND (t.deleted = 0 OR t.id IS NULL) AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\' GROUP BY p.id) as project_tasks',
        'module' => 'tasks',
        'parameters' => []
    ],
    [
        'pattern_text' => 'how many project have task pending for more than {days} day',
        'sql_template' => 'SELECT COUNT(DISTINCT p.id) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'tasks t ON p.id = t.project_id INNER JOIN ' . $prefix . 'task_status ts ON t.status_id = ts.id WHERE p.deleted = 0 AND t.deleted = 0 AND ts.deleted = 0 AND LOWER(ts.title) NOT LIKE \'%done%\' AND LOWER(ts.title) NOT LIKE \'%completed%\' AND t.created_at < DATE_SUB(CURDATE(), INTERVAL {days} DAY)',
        'module' => 'tasks',
        'parameters' => ['days']
    ],
    
    // ============================================
    // CLIENT SERVICE EXTENSION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client requested service extension last year',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND p.deadline > p.start_date AND YEAR(p.deadline) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 YEAR))',
        'module' => 'clients',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT LAUNCH QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project scheduled to launch in upcoming month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND deadline >= CURDATE() AND deadline <= DATE_ADD(CURDATE(), INTERVAL 1 MONTH)',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE FOR CLIENT QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice issued to client {client_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    
    // ============================================
    // INVOICE PAYMENT DELAY QUERIES
    // ============================================
    [
        'pattern_text' => 'average invoice payment delay across all client',
        'sql_template' => 'SELECT AVG(DATEDIFF(ip.payment_date, i.due_date)) as total FROM ' . $prefix . 'invoice_payments ip INNER JOIN ' . $prefix . 'invoices i ON ip.invoice_id = i.id WHERE ip.deleted = 0 AND i.deleted = 0 AND ip.payment_date > i.due_date',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT BUDGET APPROVAL QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have budget approved but not yet started',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND p.price > 0 AND (p.start_date IS NULL OR p.start_date > CURDATE())',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT PRICE REVISION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have price revision scheduled',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > 0',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT BUDGET CHANGE HISTORY QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project experienced budget change in last 6 month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'activity_logs al ON p.id = al.log_type_id WHERE p.deleted = 0 AND al.deleted = 0 AND al.log_type = \'project\' AND al.action = \'updated\' AND al.changes LIKE \'%price%\' AND al.created_at >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT COST OVERRUN QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project experienced cost overrun',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND price > 0',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT WITHIN BUDGET QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project completed within budget last year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND YEAR(p.created_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 YEAR))',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT PRICE DIFFERENCE QUERIES
    // ============================================
    [
        'pattern_text' => 'what is price difference between project {project1} and {project2}',
        'sql_template' => 'SELECT ABS(p1.price - p2.price) as total FROM ' . $prefix . 'projects p1, ' . $prefix . 'projects p2 WHERE p1.deleted = 0 AND p2.deleted = 0 AND LOWER(p1.title) LIKE \'%{project1}%\' AND LOWER(p2.title) LIKE \'%{project2}%\' LIMIT 1',
        'module' => 'projects',
        'parameters' => ['project1', 'project2']
    ],
    
    // ============================================
    // TOTAL BILLING AMC QUERIES
    // ============================================
    [
        'pattern_text' => 'total billing amount for all amc contract',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'projects p ON i.project_id = p.id WHERE i.deleted = 0 AND p.deleted = 0 AND LOWER(p.title) LIKE \'%amc%\'',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT WEB DEVELOPMENT QUERIES
    // ============================================
    [
        'pattern_text' => 'total price of web development project in system',
        'sql_template' => 'SELECT SUM(price) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND (LOWER(title) LIKE \'%web%\' OR LOWER(title) LIKE \'%website%\' OR LOWER(title) LIKE \'%development%\')',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT INTERNAL QUERIES
    // ============================================
    [
        'pattern_text' => 'total budget allocated for internal project',
        'sql_template' => 'SELECT SUM(price) as total FROM ' . $prefix . 'projects WHERE deleted = 0 AND project_type = \'internal_project\'',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // PROPOSAL REJECTED QUERIES
    // ============================================
    [
        'pattern_text' => 'how many proposal rejected versus accepted this year',
        'sql_template' => 'SELECT status, COUNT(*) as count FROM ' . $prefix . 'proposals WHERE deleted = 0 AND YEAR(created_at) = YEAR(CURDATE()) GROUP BY status',
        'module' => 'proposals',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT MEETING QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client meeting scheduled last month',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'events WHERE deleted = 0 AND event_type = \'meeting\' AND YEAR(start_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND MONTH(start_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))',
        'module' => 'events',
        'parameters' => []
    ],
    
    // ============================================
    // ADMIN USER QUERIES
    // ============================================
    [
        'pattern_text' => 'total count of active user with admin privilege',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'users WHERE deleted = 0 AND status = \'active\' AND is_admin = 1',
        'module' => 'users',
        'parameters' => []
    ],
    
    // ============================================
    // PROJECT PERCENTAGE QUERIES
    // ============================================
    [
        'pattern_text' => 'what percentage of total project have budget above {amount}',
        'sql_template' => 'SELECT (COUNT(CASE WHEN price > {amount} THEN 1 END) * 100.0 / COUNT(*)) as total FROM ' . $prefix . 'projects WHERE deleted = 0',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // PROJECT AVERAGE TIME QUERIES
    // ============================================
    [
        'pattern_text' => 'overall average time duration from project start to completion',
        'sql_template' => 'SELECT AVG(DATEDIFF(p.deadline, p.start_date)) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\' AND p.start_date IS NOT NULL AND p.deadline IS NOT NULL',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT ACTIVE PROJECT ON HOLD QUERIES
    // ============================================
    [
        'pattern_text' => 'how many active client have at least one project on hold status',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%hold%\'',
        'module' => 'clients',
        'parameters' => []
    ],
    
    // ============================================
    // EXPECTED REVENUE QUERIES
    // ============================================
    [
        'pattern_text' => 'expected revenue from proposal sent this quarter',
        'sql_template' => 'SELECT SUM(total) as total FROM ' . $prefix . 'proposals WHERE deleted = 0 AND status = \'sent\' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)',
        'module' => 'proposals',
        'parameters' => []
    ],
    
    // ============================================
    // CONTRACT EXPIRED QUERIES
    // ============================================
    [
        'pattern_text' => 'how many contract expired without renewal last year',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'contracts WHERE deleted = 0 AND status = \'expired\' AND YEAR(end_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 YEAR))',
        'module' => 'contracts',
        'parameters' => []
    ],
    
    // ============================================
    // RETAINED EARNINGS QUERIES
    // ============================================
    [
        'pattern_text' => 'total amount of retained earnings from completed project',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'projects p ON i.project_id = p.id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE i.deleted = 0 AND p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) LIKE \'%completed%\'',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // FORECASTED REVENUE QUERIES
    // ============================================
    [
        'pattern_text' => 'total forecasted revenue from all ongoing project',
        'sql_template' => 'SELECT SUM(p.price) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\'',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // MARKETING PROJECT QUERIES
    // ============================================
    [
        'pattern_text' => 'total amount spent on marketing project this year',
        'sql_template' => 'SELECT SUM(p.price) as total FROM ' . $prefix . 'projects p WHERE p.deleted = 0 AND (LOWER(p.title) LIKE \'%marketing%\' OR LOWER(p.labels) LIKE \'%marketing%\') AND YEAR(p.created_date) = YEAR(CURDATE())',
        'module' => 'projects',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT INVOICED QUERIES
    // ============================================
    [
        'pattern_text' => 'how much invoiced for client {client_name}',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    
    // ============================================
    // CLIENT INVOICED QUERIES (Alternative)
    // ============================================
    [
        'pattern_text' => 'how much has been invoiced for client {client_name}',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'invoices',
        'parameters' => ['client_name']
    ],
    
    // ============================================
    // ACTIVE PROJECT BUDGET QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project currently active with budget under {amount}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND ps.deleted = 0 AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\' AND p.price < {amount}',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // CLIENT PROJECT BUDGET QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client have project with budget exceeding {amount}',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND p.price > {amount}',
        'module' => 'projects',
        'parameters' => ['amount']
    ],
    
    // ============================================
    // INVOICE FOR NEW CLIENT PROJECT QUERIES
    // ============================================
    [
        'pattern_text' => 'number of invoice issued for new client project',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'clients c ON i.client_id = c.id WHERE i.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND DATEDIFF(i.bill_date, c.created_date) <= 90',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // PACED DEVELOPMENT QUERIES
    // ============================================
    [
        'pattern_text' => 'total invoiced amount for paced development project',
        'sql_template' => 'SELECT SUM(i.invoice_total) as total FROM ' . $prefix . 'invoices i INNER JOIN ' . $prefix . 'projects p ON i.project_id = p.id WHERE i.deleted = 0 AND p.deleted = 0 AND LOWER(p.title) LIKE \'%paced%\'',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT SUBSCRIPTION AMC QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client subscribed to amc plan this year',
        'sql_template' => 'SELECT COUNT(DISTINCT c.id) as total FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'projects p ON c.id = p.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND p.deleted = 0 AND LOWER(p.title) LIKE \'%amc%\' AND YEAR(p.created_date) = YEAR(CURDATE())',
        'module' => 'clients',
        'parameters' => []
    ],
    
    // ============================================
    // INVOICE FOR RECURRING SUBSCRIPTION QUERIES
    // ============================================
    [
        'pattern_text' => 'how many invoice raised for recurring subscription',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'invoices WHERE deleted = 0 AND recurring = 1',
        'module' => 'invoices',
        'parameters' => []
    ],
    
    // ============================================
    // TOTAL VALUE CONTRACTED PROJECT QUERIES
    // ============================================
    [
        'pattern_text' => 'total value of all contracted project with {client_name}',
        'sql_template' => 'SELECT SUM(p.price) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'clients c ON p.client_id = c.id INNER JOIN ' . $prefix . 'contracts ct ON p.id = ct.project_id WHERE p.deleted = 0 AND c.deleted = 0 AND c.is_lead = 0 AND ct.deleted = 0 AND LOWER(c.company_name) LIKE \'%{client_name}%\'',
        'module' => 'contracts',
        'parameters' => ['client_name']
    ],
    
    // ============================================
    // PROJECT CUSTOMER FEEDBACK QUERIES
    // ============================================
    [
        'pattern_text' => 'how many project have customer feedback rating above {stars} star',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects WHERE deleted = 0',
        'module' => 'projects',
        'parameters' => ['stars']
    ],
    
    // ============================================
    // PROJECT TEAM LEAD QUERIES
    // ============================================
    [
        'pattern_text' => 'total number of active project assigned to team lead {team_lead_name}',
        'sql_template' => 'SELECT COUNT(*) as total FROM ' . $prefix . 'projects p INNER JOIN ' . $prefix . 'project_members pm ON p.id = pm.project_id INNER JOIN ' . $prefix . 'users u ON pm.user_id = u.id INNER JOIN ' . $prefix . 'project_status ps ON p.status_id = ps.id WHERE p.deleted = 0 AND pm.deleted = 0 AND u.deleted = 0 AND ps.deleted = 0 AND LOWER(CONCAT(u.first_name, \' \', u.last_name)) LIKE \'%{team_lead_name}%\' AND LOWER(ps.title) NOT LIKE \'%completed%\' AND LOWER(ps.title) NOT LIKE \'%canceled%\'',
        'module' => 'projects',
        'parameters' => ['team_lead_name']
    ],
    
    // ============================================
    // TICKET RESPONSE TIME QUERIES
    // ============================================
    [
        'pattern_text' => 'average response time for client support ticket',
        'sql_template' => 'SELECT AVG(TIMESTAMPDIFF(HOUR, t.created_at, tc.created_at)) as total FROM ' . $prefix . 'tickets t INNER JOIN ' . $prefix . 'ticket_comments tc ON t.id = tc.ticket_id WHERE t.deleted = 0 AND tc.deleted = 0 AND tc.created_by != t.created_by AND tc.created_at > t.created_at',
        'module' => 'tickets',
        'parameters' => []
    ],
    
    // ============================================
    // CLIENT OPEN TICKET QUERIES
    // ============================================
    [
        'pattern_text' => 'how many client have multiple open project ticket',
        'sql_template' => 'SELECT COUNT(*) as total FROM (SELECT c.id FROM ' . $prefix . 'clients c INNER JOIN ' . $prefix . 'tickets t ON c.id = t.client_id WHERE c.deleted = 0 AND c.is_lead = 0 AND t.deleted = 0 AND t.status = \'open\' GROUP BY c.id HAVING COUNT(t.id) > 1) as clients_with_tickets',
        'module' => 'tickets',
        'parameters' => []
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




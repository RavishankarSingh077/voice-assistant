<?php
/**
 * Chatbot Tables Installation Script
 * 
 * This script creates the necessary database tables for chatbot tracking,
 * caching, analytics, and learning features.
 * 
 * Usage:
 * 1. Access via browser: /plugins/crm-chatbot/install/install_tables.php
 * 2. Or run via CLI: php plugins/crm-chatbot/install/install_tables.php
 */

// Prevent direct access in production
if (php_sapi_name() !== 'cli') {
    // Allow only if accessed from localhost or with admin auth
    $allowed = false;
    if (isset($_SERVER['HTTP_HOST']) && 
        ($_SERVER['HTTP_HOST'] === 'localhost' || 
         $_SERVER['HTTP_HOST'] === '127.0.0.1' ||
         strpos($_SERVER['HTTP_HOST'], 'localhost') !== false)) {
        $allowed = true;
    }
    
    if (!$allowed) {
        die('This script can only be run from localhost or via CLI. For production, use migrations or run via CLI.');
    }
}

// Set error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Get base path
$base_path = dirname(dirname(dirname(dirname(__FILE__))));
$app_path = $base_path . '/app';

// Check if CodeIgniter is available
if (!file_exists($base_path . '/system/bootstrap.php')) {
    die('CodeIgniter not found. Please run this from the CRM root directory.');
}

// Read database config directly (without loading CodeIgniter)
$db_config_file = $app_path . '/Config/Database.php';
if (!file_exists($db_config_file)) {
    die('Database config file not found: ' . $db_config_file . "\n");
}

// Extract database config from file
$db_config_content = file_get_contents($db_config_file);
preg_match("/'default'\s*=>\s*\[(.*?)\]/s", $db_config_content, $matches);

// Parse config values
$hostname = 'localhost';
$username = 'root';
$password = '';
$database = 'fasccrm1';
$dbprefix = 'rise_';

// Extract values using regex (handle both single and double quotes, and tabs/spaces)
if (preg_match("/['\"]hostname['\"]\s*=>\s*['\"]([^'\"]+)['\"]/", $db_config_content, $m)) $hostname = $m[1];
if (preg_match("/['\"]username['\"]\s*=>\s*['\"]([^'\"]+)['\"]/", $db_config_content, $m)) $username = $m[1];
if (preg_match("/['\"]password['\"]\s*=>\s*['\"]([^'\"]*)['\"]/", $db_config_content, $m)) $password = $m[1];
if (preg_match("/['\"]database['\"]\s*=>\s*['\"]([^'\"]+)['\"]/", $db_config_content, $m)) $database = $m[1];
if (preg_match("/['\"]DBPrefix['\"]\s*=>\s*['\"]([^'\"]+)['\"]/", $db_config_content, $m)) $dbprefix = $m[1];

try {
    echo "========================================\n";
    echo "Chatbot Tables Installation\n";
    echo "========================================\n";
    echo "Database: $database\n";
    echo "Prefix: $dbprefix\n";
    echo "Host: $hostname\n";
    echo "========================================\n\n";
    
    // Connect to database
    $mysqli = new mysqli($hostname, $username, $password, $database);
    
    if ($mysqli->connect_error) {
        die("Connection failed: " . $mysqli->connect_error . "\n");
    }
    
    echo "✓ Connected to database\n";
    
    // Read SQL file
    $sql_file = dirname(__FILE__) . '/../database/chatbot_tables.sql';
    
    if (!file_exists($sql_file)) {
        die("SQL file not found: $sql_file\n");
    }
    
    $sql = file_get_contents($sql_file);
    
    // Replace table prefix
    $sql = str_replace('`rise_', '`' . $dbprefix, $sql);
    
    echo "✓ SQL file loaded\n";
    echo "✓ Table prefix applied: $dbprefix\n\n";
    
    // Execute SQL
    echo "Creating tables...\n";
    echo "----------------------------------------\n";
    
    // Execute SQL using multi_query to handle multiple statements
    $tables_created = 0;
    $errors = 0;
    
    // Remove comments and clean SQL
    $sql = preg_replace('/--.*$/m', '', $sql); // Remove single-line comments
    $sql = preg_replace('/\/\*.*?\*\//s', '', $sql); // Remove multi-line comments
    
    // Split by semicolon but keep CREATE TABLE statements together
    $statements = preg_split('/;\s*(?=CREATE TABLE)/i', $sql);
    
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if (empty($statement) || stripos($statement, 'CREATE TABLE') === false) {
            continue;
        }
        
        // Extract table name for logging
        if (preg_match('/CREATE TABLE.*?`([^`]+)`/i', $statement, $matches)) {
            $table_name = $matches[1];
            
            // Check if table exists
            $check_query = "SHOW TABLES LIKE '$table_name'";
            $result = $mysqli->query($check_query);
            
            if ($result && $result->num_rows > 0) {
                echo "⚠ Table '$table_name' already exists. Skipping...\n";
                continue;
            }
            
            // Execute CREATE TABLE
            if ($mysqli->query($statement . ';')) {
                echo "✓ Created table: $table_name\n";
                $tables_created++;
            } else {
                echo "✗ Error creating table '$table_name': " . $mysqli->error . "\n";
                $errors++;
            }
        }
    }
    
    echo "----------------------------------------\n";
    echo "Installation Complete!\n";
    echo "========================================\n";
    echo "Tables created: $tables_created\n";
    
    if ($errors > 0) {
        echo "Errors: $errors\n";
    } else {
        echo "✓ All tables created successfully!\n";
    }
    
    echo "\n";
    echo "Next steps:\n";
    echo "1. Verify tables in database\n";
    echo "2. Enable tracking in config.php\n";
    echo "3. Test chatbot queries\n";
    echo "\n";
    
    $mysqli->close();
    
} catch (Exception $e) {
    die("Error: " . $e->getMessage() . "\n");
}


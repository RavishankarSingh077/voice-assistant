# How the Chatbot Works Offline

## Overview
The chatbot uses a **3-tier fallback system** that works **completely offline** for most queries. Only new/unusual queries require internet (Groq API).

---

## 📁 Key Files

### 1. Main Controller
**File:** `app/Controllers/Chatbot.php`
- **Line 290-484:** Main flow (`process_message` method)
- **Line 1015-1200:** Pattern matching & dynamic SQL (`try_dynamic_sql_generation`)
- **Line 2194-2794:** Regex fallback (`parse_and_respond`)
- **Line 6170-6350:** Pattern matching logic (`match_learned_pattern`)
- **Line 6357-6441:** Template filling (`fill_pattern_template`)

### 2. Database Table
**Table:** `rise_chatbot_patterns`
- Stores learned patterns with SQL templates
- **Location:** Created by `plugins/crm-chatbot/install/install_tables.php`
- **Seeded by:** `plugins/crm-chatbot/install/seed_patterns.php`

### 3. Configuration
**File:** `plugins/crm-chatbot/config.php`
- Controls pattern learning, caching, Groq API settings

---

## 🔄 Complete Flow (Step by Step)

### **Step 1: User sends message**
```
User: "How many projects we have for 'Easy Padhai' client?"
```

### **Step 2: Main Entry Point**
**File:** `app/Controllers/Chatbot.php` → `process_message()` (Line 290)

```php
// Line 363: First tries dynamic SQL generation (includes pattern matching)
$response = $this->try_dynamic_sql_generation($message);
```

### **Step 3: Pattern Matching (OFFLINE - Tier 1)**
**File:** `app/Controllers/Chatbot.php` → `try_dynamic_sql_generation()` (Line 1015)

```php
// Line 1034-1086: Check patterns from database
if ($this->pattern_learning_enabled) {
    $pattern_match = $this->match_learned_pattern($message);
    
    if ($pattern_match !== null) {
        // Pattern found! Use SQL template directly
        $sql = $pattern_match['sql'];
        $db_result = $this->execute_dynamic_sql($sql, $module, $message);
        return $response; // ✅ OFFLINE - No internet needed!
    }
}
```

**Pattern Matching Details:**
- **Function:** `match_learned_pattern()` (Line 6170)
- **Database Query:** Reads from `rise_chatbot_patterns` table
- **Matching Logic:**
  1. Normalizes query words (handles plurals, variations)
  2. Compares with pattern text in database
  3. Extracts parameters (client names, status, etc.)
  4. Fills SQL template with extracted values
  5. Returns matched pattern with SQL

**Example Pattern in Database:**
```sql
pattern_text: "how many projects we have for {client_name} client"
sql_template: "SELECT COUNT(*) as total FROM rise_projects p 
                INNER JOIN rise_clients c ON p.client_id = c.id 
                WHERE p.deleted = 0 AND c.deleted = 0 
                AND c.is_lead = 0 
                AND LOWER(c.company_name) LIKE '%{client_name}%'"
```

### **Step 4: Regex Fallback (OFFLINE - Tier 2)**
**File:** `app/Controllers/Chatbot.php` → `parse_and_respond()` (Line 2194)

If pattern matching fails, tries hardcoded regex patterns:

```php
// Line 2324-2344: Project count queries
if (preg_match('/\b(how many|total|count|number of).*project/i', $message)) {
    return $this->get_project_count('all');
}

// Line 2354-2356: Client count queries
if (preg_match('/\b(how many|total|count|number of).*client/i', $message)) {
    return $this->get_client_count();
}

// Line 2359-2367: Task count queries
if (preg_match('/\b(how many|total|count|number of).*task/i', $message)) {
    return $this->get_task_info('my_tasks');
}
```

**Regex Patterns Cover:**
- "How many clients?"
- "How many projects?"
- "How many invoices?"
- "List clients"
- "Show tasks"
- "Invoice total"
- And many more...

### **Step 5: Groq API (ONLINE - Tier 3)**
**File:** `app/Controllers/Chatbot.php` → `try_dynamic_sql_generation()` (Line 1091-1200)

**Only called if:**
- Pattern matching fails
- Regex fallback fails
- Query is completely new/unusual

```php
// Line 1091-1117: Check if Groq is enabled
if ($this->use_groq && $has_api_key) {
    $groq = new \Groq_api($this->groq_config);
    $sql_result = $groq->generate_sql($message, $schema);
    // ⚠️ REQUIRES INTERNET
}
```

---

## 🗄️ Database Structure

### Table: `rise_chatbot_patterns`
```sql
CREATE TABLE `rise_chatbot_patterns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pattern_text` varchar(255) NOT NULL,
  `sql_template` text NOT NULL,
  `module` varchar(50) DEFAULT NULL,
  `parameters` text DEFAULT NULL,
  `success_rate` decimal(5,2) DEFAULT 100.00,
  `usage_count` int(11) DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pattern_text` (`pattern_text`),
  KEY `idx_success_rate` (`success_rate`),
  KEY `idx_usage_count` (`usage_count`)
);
```

**Current Patterns:** 31 patterns stored (as of last seed)

---

## 📊 Offline vs Online Breakdown

### ✅ **Works 100% Offline:**
1. **Pattern Matching** - Reads from database, no API calls
2. **Regex Patterns** - Hardcoded in PHP, no API calls
3. **SQL Execution** - Direct database queries
4. **Response Formatting** - Can use Groq for refinement, but has fallback

### ⚠️ **Requires Internet:**
1. **Groq API** - Only for new queries not in patterns/regex
2. **Response Refinement** - Optional, has fallback formatting

---

## 🎯 Why It Works Offline

### Pattern Matching (Tier 1)
- **Source:** Database table `rise_chatbot_patterns`
- **Speed:** Fast (direct SQL query)
- **Coverage:** 31+ common patterns
- **Internet:** ❌ Not required

### Regex Fallback (Tier 2)
- **Source:** Hardcoded PHP regex patterns
- **Speed:** Very fast (in-memory matching)
- **Coverage:** 20+ common query types
- **Internet:** ❌ Not required

### Groq API (Tier 3)
- **Source:** External API call
- **Speed:** Slower (network request)
- **Coverage:** Any query (AI-generated SQL)
- **Internet:** ✅ Required

---

## 🔍 Example: Query Flow

**Query:** "How many projects we have for 'Easy Padhai' client?"

### Flow:
1. ✅ **Pattern Match Found:** `"how many projects we have for {client_name} client"`
2. ✅ **Extract Client:** "Easy Padhai"
3. ✅ **Fill SQL Template:**
   ```sql
   SELECT COUNT(*) as total 
   FROM rise_projects p 
   INNER JOIN rise_clients c ON p.client_id = c.id 
   WHERE p.deleted = 0 AND c.deleted = 0 
   AND c.is_lead = 0 
   AND LOWER(c.company_name) LIKE '%Easy Padhai%'
   ```
4. ✅ **Execute SQL:** Direct database query
5. ✅ **Return Result:** "You have 4 projects for Easy Padhai client."
6. ❌ **No Internet Used:** Everything from database/patterns

---

## 📝 Summary

**Offline Components:**
- ✅ Pattern database (`rise_chatbot_patterns`)
- ✅ Regex patterns (hardcoded in `parse_and_respond`)
- ✅ SQL execution (direct database)
- ✅ Response formatting (with fallback)

**Online Components:**
- ⚠️ Groq API (only for new queries)
- ⚠️ Response refinement (optional, has fallback)

**Result:** Most queries work **100% offline** because they match existing patterns or regex. Only completely new queries need internet.

---

## 🛠️ Adding More Offline Patterns

To make more queries work offline, add patterns to database:

**File:** `plugins/crm-chatbot/install/seed_patterns.php`

**Run:** `php plugins/crm-chatbot/install/seed_patterns.php`

This adds patterns to database, making them work offline immediately!



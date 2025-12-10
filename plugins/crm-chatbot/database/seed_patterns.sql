-- Seed patterns for rise_chatbot_patterns (approx. 30 patterns to cover ~110 queries)
-- Adjust table/column names if your schema differs. Uses regex-like patterns and placeholders {1},{2}
-- FIXED: Includes pattern_hash to avoid duplicate entry errors

-- Option 1: Use INSERT IGNORE to skip duplicates (RECOMMENDED)
-- This will skip any patterns that already exist (based on pattern_hash)
INSERT IGNORE INTO rise_chatbot_patterns (pattern_hash, pattern_text, sql_template, module, success_rate) VALUES
-- Greeting patterns (conversational queries)
(MD5('^(hi|hello|hey|greetings|good morning|good afternoon|good evening)$'), '^(hi|hello|hey|greetings|good morning|good afternoon|good evening)$', 'SELECT "Hello! I''m your CRM assistant. I can help you with information about invoices, clients, projects, tasks, leads, and more. What would you like to know?" AS response', 'greeting', 100),
(MD5('(?:how|what)\\s+can\\s+(?:you|u)\\s+(?:help|do|assist)'), '(?:how|what)\\s+can\\s+(?:you|u)\\s+(?:help|do|assist)', 'SELECT "I can help you with information about invoices, clients, projects, tasks, leads, subscriptions, and more. Try asking: ''How many invoices this month?'', ''List of projects'', ''Client names'', or ''Invoice amounts''" AS response', 'greeting', 100),
-- Project price / budget lookup (by name) - FIXED: Supports special characters (&, :, etc.)
(MD5('(?:what\\s+is\\s+)?(?:the\\s+)?(?:price|cost|budget|value|quoted|assigned)\\s+(?:for|of|the)?\\s*(?:the\\s+)?(?:project\\s+)?\"?([A-Za-z0-9\\s\\.\\-\\&:]+)\"?\\s*(?:project)?'), '(?:what\\s+is\\s+)?(?:the\\s+)?(?:price|cost|budget|value|quoted|assigned)\\s+(?:for|of|the)?\\s*(?:the\\s+)?(?:project\\s+)?\"?([A-Za-z0-9\\s\\.\\-\\&:]+)\"?\\s*(?:project)?', 'SELECT title, price FROM rise_projects WHERE deleted=0 AND LOWER(title) LIKE LOWER("%{1}%") LIMIT 5', 'projects', 98),
(MD5('(?:price|cost|budget|value)\\s+(?:for|of)\\s+(?:project\\s+)?([A-Za-z0-9\\s\\.\\-\\&:]+)'), '(?:price|cost|budget|value)\\s+(?:for|of)\\s+(?:project\\s+)?([A-Za-z0-9\\s\\.\\-\\&:]+)', 'SELECT title, price FROM rise_projects WHERE deleted=0 AND LOWER(title) LIKE LOWER("%{1}%") LIMIT 5', 'projects', 97),

-- Project count by client
(MD5('(?:how many|number of|count|total)\\s+projects?\\s+(?:for|of)\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), '(?:how many|number of|count|total)\\s+projects?\\s+(?:for|of)\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_clients c ON p.client_id=c.id WHERE p.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'projects', 96),

-- Project count by status (open/hold/completed/cancelled) - FIXED: Uses JOIN with rise_project_status
(MD5('(?:how many|number of|count|total)\\s+projects?.*\\bstatus\\s+\"?(open|hold|closed|completed|cancelled)\"?'), '(?:how many|number of|count|total)\\s+projects?.*\\bstatus\\s+\"?(open|hold|closed|completed|cancelled)\"?', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)=LOWER("{1}")', 'projects', 96),
(MD5('projects?\\s+(?:status\\s+)?\"?(open|hold|closed|completed|cancelled)\"?'), 'projects?\\s+(?:status\\s+)?\"?(open|hold|closed|completed|cancelled)\"?', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)=LOWER("{1}")', 'projects', 95),

-- Invoice count by client
(MD5('(?:how many|number of|count|total)\\s+invoices?.*\\bfor\\b\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), '(?:how many|number of|count|total)\\s+invoices?.*\\bfor\\b\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COUNT(*) AS count FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'invoices', 96),

-- Invoice total by client
(MD5('(?:total|sum|amount)\\s+of\\s+invoices?\\s+(?:for|of)\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), '(?:total|sum|amount)\\s+of\\s+invoices?\\s+(?:for|of)\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COALESCE(SUM(i.invoice_total),0) AS total FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'invoices', 97),

-- Invoice count by status for client - FIXED: Paid invoices check properly
(MD5('(?:how many|count)\\s+invoices?.*\\b(?:have\\s+been\\s+)?(?:status\\s+)?\"?(paid)\"?.*\\bfor\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), '(?:how many|count)\\s+invoices?.*\\b(?:have\\s+been\\s+)?(?:status\\s+)?\"?(paid)\"?.*\\bfor\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COUNT(*) AS count FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND LOWER(i.status)=\'paid\' AND LOWER(c.company_name) LIKE LOWER("%{2}%")', 'invoices', 95),
(MD5('(?:how many|count)\\s+invoices?.*\\b(status)\\s+\"?(unpaid|overdue|draft)\"?.*\\bfor\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), '(?:how many|count)\\s+invoices?.*\\b(status)\\s+\"?(unpaid|overdue|draft)\"?.*\\bfor\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COUNT(*) AS count FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND LOWER(i.status) IN (\'unpaid\',\'not_paid\',\'overdue\',\'pending\') AND LOWER(c.company_name) LIKE LOWER("%{3}%")', 'invoices', 95),

-- Invoice total (global, period filters) - FIXED: Explicit year filter
(MD5('(?:total|sum)\\s+of\\s+all\\s+invoices?(?:\\s+this\\s+month)?'), '(?:total|sum)\\s+of\\s+all\\s+invoices?(?:\\s+this\\s+month)?', 'SELECT COALESCE(SUM(invoice_total),0) AS total FROM rise_invoices WHERE deleted=0 AND YEAR(bill_date)=YEAR(CURDATE()) AND MONTH(bill_date)=MONTH(CURDATE())', 'invoices', 95),
(MD5('(?:total|sum)\\s+of\\s+all\\s+invoices?\\s+(?:amounts?|total)?\\s+this\\s+year'), '(?:total|sum)\\s+of\\s+all\\s+invoices?\\s+(?:amounts?|total)?\\s+this\\s+year', 'SELECT COALESCE(SUM(invoice_total),0) AS total FROM rise_invoices WHERE deleted=0 AND YEAR(bill_date)=YEAR(CURDATE())', 'invoices', 95),
(MD5('(?:what\\s+is\\s+)?(?:the\\s+)?sum\\s+of\\s+all\\s+invoice\\s+amounts?\\s+this\\s+year'), '(?:what\\s+is\\s+)?(?:the\\s+)?sum\\s+of\\s+all\\s+invoice\\s+amounts?\\s+this\\s+year', 'SELECT COALESCE(SUM(invoice_total),0) AS total FROM rise_invoices WHERE deleted=0 AND YEAR(bill_date)=YEAR(CURDATE())', 'invoices', 95),

-- Invoice overdue/unpaid count (global) - FIXED: Include not_paid in overdue
(MD5('how many\\s+invoices?.*\\boverdue\\b'), 'how many\\s+invoices?.*\\boverdue\\b', 'SELECT COUNT(*) AS count FROM rise_invoices WHERE deleted=0 AND LOWER(status) IN (\'overdue\',\'unpaid\',\'not_paid\',\'pending\')', 'invoices', 95),
(MD5('how many\\s+invoices?.*\\bunpaid\\b'), 'how many\\s+invoices?.*\\bunpaid\\b', 'SELECT COUNT(*) AS count FROM rise_invoices WHERE deleted=0 AND LOWER(status) IN (\'unpaid\',\'not_paid\',\'pending\')', 'invoices', 95),

-- Projects completed last month - FIXED: Uses JOIN with rise_project_status
(MD5('projects?.*(completed).*last\\s+month'), 'projects?.*(completed).*last\\s+month', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)="completed" AND YEAR(p.deadline)=YEAR(CURDATE() - INTERVAL 1 MONTH) AND MONTH(p.deadline)=MONTH(CURDATE() - INTERVAL 1 MONTH)', 'projects', 94),

-- Leads by status - FIXED: Proper lead_status_id join (numeric, no LOWER)
(MD5('how many\\s+leads?.*(?:marked\\s+as|status)\\s+\"?(new|qualified|discussion|negotiation|won|lost)\"?'), 'how many\\s+leads?.*(?:marked\\s+as|status)\\s+\"?(new|qualified|discussion|negotiation|won|lost)\"?', 'SELECT COUNT(*) AS count FROM rise_clients c JOIN rise_lead_status ls ON c.lead_status_id=ls.id WHERE c.deleted=0 AND c.is_lead=1 AND ls.deleted=0 AND LOWER(ls.title)=LOWER("{1}")', 'leads', 95),

-- Average invoice amount (client)
(MD5('average\\s+invoice\\s+amount\\s+for\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), 'average\\s+invoice\\s+amount\\s+for\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT AVG(i.invoice_total) AS avg_amount FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'invoices', 95),

-- Project budgets above threshold
(MD5('projects?.*budget\\s+(?:above|over|greater than)\\s+([0-9,\\.]+)'), 'projects?.*budget\\s+(?:above|over|greater than)\\s+([0-9,\\.]+)', 'SELECT COUNT(*) AS count FROM rise_projects WHERE deleted=0 AND price > {1}', 'projects', 95),
(MD5('projects?.*budget\\s+between\\s+([0-9,\\.]+)\\s+and\\s+([0-9,\\.]+)'), 'projects?.*budget\\s+between\\s+([0-9,\\.]+)\\s+and\\s+([0-9,\\.]+)', 'SELECT COUNT(*) AS count FROM rise_projects WHERE deleted=0 AND price BETWEEN {1} AND {2}', 'projects', 95),

-- Highest priced project
(MD5('highest\\s+(?:price|budget|value)\\s+project'), 'highest\\s+(?:price|budget|value)\\s+project', 'SELECT title, price FROM rise_projects WHERE deleted=0 ORDER BY price DESC LIMIT 1', 'projects', 96),

-- Active subscriptions count
(MD5('how many\\s+subscriptions?.*(active)'), 'how many\\s+subscriptions?.*(active)', 'SELECT COUNT(*) AS count FROM rise_subscriptions WHERE deleted=0 AND LOWER(status)="active"', 'subscriptions', 94),

-- Invoice count this month
(MD5('how many\\s+invoices?.*this\\s+month'), 'how many\\s+invoices?.*this\\s+month', 'SELECT COUNT(*) AS count FROM rise_invoices WHERE deleted=0 AND YEAR(bill_date)=YEAR(CURDATE()) AND MONTH(bill_date)=MONTH(CURDATE())', 'invoices', 95),

-- Invoice count last month
(MD5('how many\\s+invoices?.*last\\s+month'), 'how many\\s+invoices?.*last\\s+month', 'SELECT COUNT(*) AS count FROM rise_invoices WHERE deleted=0 AND YEAR(bill_date)=YEAR(CURDATE() - INTERVAL 1 MONTH) AND MONTH(bill_date)=MONTH(CURDATE() - INTERVAL 1 MONTH)', 'invoices', 94),

-- Overdue invoices > 30 days
(MD5('invoices?.*overdue.*30\\s+days'), 'invoices?.*overdue.*30\\s+days', 'SELECT COUNT(*) AS count FROM rise_invoices WHERE deleted=0 AND LOWER(status) IN ("overdue","unpaid","not_paid") AND DATEDIFF(CURDATE(), bill_date) > 30', 'invoices', 94),

-- Projects on hold status (generic) - FIXED: Uses JOIN with rise_project_status
(MD5('projects?.*on\\s+hold'), 'projects?.*on\\s+hold', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)="hold"', 'projects', 95),

-- Clients with multiple projects
(MD5('clients?.*multiple\\s+projects'), 'clients?.*multiple\\s+projects', 'SELECT COUNT(*) AS count FROM (SELECT client_id, COUNT(*) c FROM rise_projects WHERE deleted=0 GROUP BY client_id HAVING c>1) t', 'clients', 94),

-- Total invoiced amount for a client (variant wording)
(MD5('how much\\s+(?:invoiced|billing|billed)\\s+for\\s+(?:client\\s+)?\"?([A-Za-z0-9\\s\\.-]+)\"?'), 'how much\\s+(?:invoiced|billing|billed)\\s+for\\s+(?:client\\s+)?\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COALESCE(SUM(i.invoice_total),0) AS total FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'invoices', 96),

-- Average project budget (client)
(MD5('average\\s+project\\s+budget\\s+for\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), 'average\\s+project\\s+budget\\s+for\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT AVG(p.price) AS avg_budget FROM rise_projects p JOIN rise_clients c ON p.client_id=c.id WHERE p.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'projects', 95),

-- Invoice count by client in last quarter
(MD5('invoices?\\s+(?:last\\s+quarter).*\\bfor\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?'), 'invoices?\\s+(?:last\\s+quarter).*\\bfor\\s+\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COUNT(*) AS count FROM rise_invoices i JOIN rise_clients c ON i.client_id=c.id WHERE i.deleted=0 AND c.deleted=0 AND QUARTER(bill_date)=QUARTER(CURDATE()-INTERVAL 3 MONTH) AND YEAR(bill_date)=YEAR(CURDATE()-INTERVAL 3 MONTH) AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'invoices', 94),

-- Completed projects this year - FIXED: Uses JOIN with rise_project_status
(MD5('projects?.*completed.*this\\s+year'), 'projects?.*completed.*this\\s+year', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)="completed" AND YEAR(p.deadline)=YEAR(CURDATE())', 'projects', 94),

-- Over-budget projects (simple placeholder, requires custom logic)
(MD5('projects?.*(over budget|cost overruns)'), 'projects?.*(over budget|cost overruns)', 'SELECT COUNT(*) AS count FROM rise_projects WHERE deleted=0 AND price > 0 AND price < actual_budget', 'projects', 90),

-- Disputed invoices
(MD5('invoices?.*disputed'), 'invoices?.*disputed', 'SELECT COUNT(*) AS count FROM rise_invoices WHERE deleted=0 AND LOWER(status)="disputed"', 'invoices', 94),

-- Additional status patterns for better coverage - FIXED: All use JOIN with rise_project_status
-- How many projects are open/hold/completed (variations)
(MD5('how many\\s+projects?\\s+(?:are\\s+)?(?:currently\\s+)?(?:with\\s+)?(?:status\\s+)?\"?(open|hold|closed|completed|cancelled)\"?'), 'how many\\s+projects?\\s+(?:are\\s+)?(?:currently\\s+)?(?:with\\s+)?(?:status\\s+)?\"?(open|hold|closed|completed|cancelled)\"?', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)=LOWER("{1}")', 'projects', 95),
-- Projects with status (variations)
(MD5('projects?\\s+(?:with\\s+)?(?:status\\s+)?\"?(open|hold|closed|completed|cancelled)\"?(?:\\s+status)?'), 'projects?\\s+(?:with\\s+)?(?:status\\s+)?\"?(open|hold|closed|completed|cancelled)\"?(?:\\s+status)?', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)=LOWER("{1}")', 'projects', 94),
-- How many projects currently open
(MD5('how many\\s+projects?\\s+(?:are\\s+)?(?:currently\\s+)?open'), 'how many\\s+projects?\\s+(?:are\\s+)?(?:currently\\s+)?open', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)="open"', 'projects', 95),
-- How many projects are on hold
(MD5('how many\\s+projects?\\s+(?:are\\s+)?(?:on\\s+)?hold'), 'how many\\s+projects?\\s+(?:are\\s+)?(?:on\\s+)?hold', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)="hold"', 'projects', 95),
-- How many projects are completed
(MD5('how many\\s+projects?\\s+(?:are\\s+)?completed'), 'how many\\s+projects?\\s+(?:are\\s+)?completed', 'SELECT COUNT(*) AS count FROM rise_projects p JOIN rise_project_status ps ON p.status_id=ps.id WHERE p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title)="completed"', 'projects', 95),
-- Project members/employees assigned to project - NEW PATTERN
(MD5('(?:how many|count)\\s+(?:employees?|users?|members?|team)\\s+(?:assigned|on|to)\\s+(?:project\\s+)?\"?([A-Za-z0-9\\s\\.-]+)\"?'), '(?:how many|count)\\s+(?:employees?|users?|members?|team)\\s+(?:assigned|on|to)\\s+(?:project\\s+)?\"?([A-Za-z0-9\\s\\.-]+)\"?', 'SELECT COUNT(DISTINCT pm.user_id) AS count FROM rise_project_members pm JOIN rise_projects p ON pm.project_id=p.id JOIN rise_clients c ON p.client_id=c.id WHERE pm.deleted=0 AND p.deleted=0 AND c.deleted=0 AND LOWER(c.company_name) LIKE LOWER("%{1}%")', 'projects', 95),
-- Clients with active projects (open + hold) - FIXED PATTERN
(MD5('(?:how many|count)\\s+clients?.*(?:currently\\s+)?(?:have\\s+)?(?:active|ongoing)\\s+projects?'), '(?:how many|count)\\s+clients?.*(?:currently\\s+)?(?:have\\s+)?(?:active|ongoing)\\s+projects?', 'SELECT COUNT(DISTINCT c.id) AS count FROM rise_clients c JOIN rise_projects p ON c.id=p.client_id JOIN rise_project_status ps ON p.status_id=ps.id WHERE c.deleted=0 AND p.deleted=0 AND ps.deleted=0 AND LOWER(ps.title) IN (\'open\',\'hold\')', 'clients', 95);


-- ============================================
-- Chatbot Tracking & Analytics Database Tables
-- ============================================
-- These tables enable query tracking, caching, learning, and analytics
-- Database prefix: rise_ (will be added automatically)
-- ============================================

-- 1. Query Tracking Table
-- Stores every user query with metadata
CREATE TABLE IF NOT EXISTS `rise_chatbot_queries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `query_text` text NOT NULL,
  `query_hash` varchar(64) NOT NULL,
  `method_used` varchar(50) DEFAULT NULL COMMENT 'dynamic_sql, predefined, regex',
  `response_time_ms` int(11) DEFAULT NULL,
  `success` tinyint(1) DEFAULT 0,
  `sql_generated` text,
  `sql_executed` text,
  `error_message` text,
  `module_detected` varchar(50) DEFAULT NULL,
  `intent_detected` varchar(100) DEFAULT NULL,
  `voice_or_text` varchar(10) DEFAULT 'text',
  `timestamp` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_query_hash` (`query_hash`),
  KEY `idx_timestamp` (`timestamp`),
  KEY `idx_success` (`success`),
  KEY `idx_module` (`module_detected`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Response Tracking Table
-- Stores responses and API usage metrics
CREATE TABLE IF NOT EXISTS `rise_chatbot_responses` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `query_id` int(11) NOT NULL,
  `response_text` text,
  `response_hash` varchar(64) DEFAULT NULL,
  `tokens_used` int(11) DEFAULT NULL,
  `api_calls_count` int(11) DEFAULT 1,
  `api_key_used` varchar(100) DEFAULT NULL,
  `formatted_response` text,
  `raw_db_result` text,
  `links_generated` int(11) DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_query_id` (`query_id`),
  KEY `idx_response_hash` (`response_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Performance Metrics Table
-- Aggregated daily performance metrics per module
CREATE TABLE IF NOT EXISTS `rise_chatbot_performance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `module` varchar(50) DEFAULT NULL,
  `query_type` varchar(50) DEFAULT NULL,
  `total_queries` int(11) DEFAULT 0,
  `success_count` int(11) DEFAULT 0,
  `failure_count` int(11) DEFAULT 0,
  `avg_response_time` decimal(10,2) DEFAULT NULL,
  `avg_tokens_used` decimal(10,2) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_date_module_type` (`date`,`module`,`query_type`),
  KEY `idx_date` (`date`),
  KEY `idx_module` (`module`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. User Feedback Table
-- Stores user ratings and corrections
CREATE TABLE IF NOT EXISTS `rise_chatbot_feedback` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `query_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `rating` tinyint(1) DEFAULT NULL COMMENT '1-5 stars',
  `was_helpful` tinyint(1) DEFAULT NULL,
  `correction_text` text,
  `timestamp` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_query_id` (`query_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_rating` (`rating`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Query Cache Table
-- Caches successful queries for fast responses
CREATE TABLE IF NOT EXISTS `rise_chatbot_cache` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `query_hash` varchar(64) NOT NULL,
  `response_text` text NOT NULL,
  `sql_used` text,
  `module` varchar(50) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `last_used` datetime DEFAULT CURRENT_TIMESTAMP,
  `hit_count` int(11) DEFAULT 1,
  `expires_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_query_hash` (`query_hash`),
  KEY `idx_expires_at` (`expires_at`),
  KEY `idx_module` (`module`),
  KEY `idx_last_used` (`last_used`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Learned Patterns Table
-- Stores successful query patterns for reuse
CREATE TABLE IF NOT EXISTS `rise_chatbot_patterns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pattern_hash` varchar(64) NOT NULL,
  `pattern_text` varchar(255) NOT NULL,
  `sql_template` text NOT NULL,
  `success_rate` decimal(5,2) DEFAULT 0.00,
  `usage_count` int(11) DEFAULT 0,
  `last_used` datetime DEFAULT CURRENT_TIMESTAMP,
  `module` varchar(50) DEFAULT NULL,
  `parameters_extracted` text COMMENT 'JSON array of extracted parameters',
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_pattern_hash` (`pattern_hash`),
  KEY `idx_module` (`module`),
  KEY `idx_success_rate` (`success_rate`),
  KEY `idx_usage_count` (`usage_count`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================
-- Indexes for Performance
-- ============================================
-- Additional indexes are already included in table definitions above

-- ============================================
-- Notes:
-- 1. All tables use utf8mb4 for full Unicode support
-- 2. Timestamps use datetime for better querying
-- 3. Query hashes use MD5 (64 chars) for fast lookups
-- 4. Foreign keys not used to avoid complexity with existing schema
-- 5. Tables are designed for high read/write performance
-- ============================================




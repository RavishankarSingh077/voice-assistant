<?php
/**
 * Test Chatbot Flow - Simulate the exact flow
 */

// Simulate the query
$message = "How many projects we have for 'Easy Padhai' client?";
$message_lower = strtolower(trim($message));

echo "========================================\n";
echo "Testing Chatbot Flow\n";
echo "========================================\n";
echo "Query: $message\n\n";

// Test pattern matching logic
$pattern_text = "how many projects we have for {client_name} client";
$pattern_text_lower = strtolower($pattern_text);

echo "Pattern: $pattern_text\n\n";

// Check if query has client name
$has_client_name = preg_match('/["\']([^"\']+)["\']/', $message) || 
                   preg_match('/\b(?:projects?|invoices?|tasks?)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/i', $message) ||
                   preg_match('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\s+(?:has|client)/i', $message) ||
                   preg_match('/\b(?:for|we have)\s+["\']?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)["\']?\s+client/i', $message) ||
                   preg_match('/\b(?:we have|for)\s+(?:projects?|invoices?|tasks?)\s+(?:for|we have)\s+["\']?([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)["\']?/i', $message);

echo "Query has client name: " . ($has_client_name ? "YES" : "NO") . "\n";

$pattern_requires_client = strpos($pattern_text_lower, '{client_name}') !== false;
echo "Pattern requires client: " . ($pattern_requires_client ? "YES" : "NO") . "\n\n";

if ($has_client_name && !$pattern_requires_client) {
    echo "❌ SKIP: Query has client but pattern doesn't require it\n";
    exit;
}
if (!$has_client_name && $pattern_requires_client) {
    echo "❌ SKIP: Pattern requires client but query doesn't have it\n";
    exit;
}

echo "✓ Pattern requirements match\n\n";

// Extract pattern words
$normalize_word = function($word) {
    $word = rtrim($word, 's');
    $word = rtrim($word, '?');
    $word = rtrim($word, '.');
    $word = rtrim($word, ',');
    return $word;
};

$pattern_words = array_filter(explode(' ', $pattern_text_lower), function($w) {
    $w = trim($w);
    return strlen($w) > 1 && 
           $w !== '{client_name}' && 
           $w !== '{status}' && 
           $w !== '{number}' &&
           !in_array($w, ['for', 'of', 'the', 'a', 'an', 'in', 'on', 'at', 'to']);
});

echo "Pattern words: " . implode(', ', $pattern_words) . "\n";

// Remove quoted text from query
$message_for_matching = preg_replace('/["\'][^"\']+["\']/', '', $message_lower);
echo "Query after removing quotes: '$message_for_matching'\n";

$query_words_raw = explode(' ', $message_for_matching);
$query_words = array_filter($query_words_raw, function($w) {
    $w = trim($w, '?.,\'"');
    return strlen($w) > 1 && 
           !in_array($w, ['for', 'of', 'the', 'a', 'an', 'in', 'on', 'at', 'to']);
});

echo "Query words: " . implode(', ', $query_words) . "\n\n";

// Match words
$match_score = 0;
$total_pattern_words = count($pattern_words);

foreach ($pattern_words as $pword) {
    $pword_trimmed = trim($pword);
    $pword_normalized = $normalize_word($pword_trimmed);
    $matched = false;
    
    foreach ($query_words as $qword) {
        $qword_clean = trim($qword, '?.,\'"');
        $qword_normalized = $normalize_word($qword_clean);
        
        if ($pword_trimmed === $qword_clean || $pword_normalized === $qword_normalized) {
            $match_score++;
            $matched = true;
            echo "✓ Matched '$pword_trimmed' with '$qword_clean'\n";
            break;
        }
    }
    
    if (!$matched) {
        echo "✗ No match for '$pword_trimmed'\n";
    }
}

$match_ratio = $total_pattern_words > 0 ? ($match_score / $total_pattern_words) : 0;

// Specificity bonus
$specificity_bonus = 0;
if ($has_client_name && strpos($pattern_text_lower, 'client') !== false) {
    $specificity_bonus = 0.2;
}
if (strpos($pattern_text_lower, '{client_name}') !== false && $has_client_name) {
    $specificity_bonus += 0.1;
}

$final_score = $match_ratio + $specificity_bonus;

echo "\nMatch score: $match_score/$total_pattern_words = " . round($match_ratio * 100, 2) . "%\n";
echo "Specificity bonus: " . round($specificity_bonus * 100, 2) . "%\n";
echo "Final score: " . round($final_score * 100, 2) . "%\n";
echo "Threshold: 60%\n";
echo "Result: " . ($final_score >= 0.6 ? "✓ MATCH" : "✗ NO MATCH") . "\n";

echo "\n========================================\n";
echo "Test Complete\n";
echo "========================================\n";



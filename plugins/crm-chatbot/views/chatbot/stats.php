<!doctype html>
<html>
<head>
    <title>Chatbot Stats</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 20px; }
        th, td { border: 1px solid #ddd; padding: 8px; }
        th { background: #f5f5f5; }
        .card { border: 1px solid #ddd; padding: 12px; border-radius: 6px; margin-bottom: 12px; }
    </style>
</head>
<body>
    <h2>Chatbot Monitoring</h2>
    <div class="card">
        <strong>Pattern Hit Rate:</strong> <?= esc($pattern_rate ?? '0') ?>%
    </div>

    <h3>Summary by Method</h3>
    <table>
        <tr><th>Method</th><th>Count</th><th>Avg Response (ms)</th><th>Success</th></tr>
        <?php if (!empty($summary)): foreach ($summary as $row): ?>
            <tr>
                <td><?= esc($row['method_used']) ?></td>
                <td><?= esc($row['count']) ?></td>
                <td><?= number_format($row['avg_ms'], 2) ?></td>
                <td><?= esc($row['success_count']) ?></td>
            </tr>
        <?php endforeach; else: ?>
            <tr><td colspan="4">No data</td></tr>
        <?php endif; ?>
    </table>

    <h3>Recent Failures</h3>
    <table>
        <tr><th>ID</th><th>Message</th><th>Method</th><th>Time (ms)</th><th>When</th></tr>
        <?php if (!empty($failures)): foreach ($failures as $f): ?>
            <tr>
                <td><?= esc($f['id'] ?? '') ?></td>
                <td><?= esc($f['message'] ?? '') ?></td>
                <td><?= esc($f['method_used'] ?? '') ?></td>
                <td><?= esc($f['response_time_ms'] ?? '') ?></td>
                <td><?= esc($f['created_at'] ?? '') ?></td>
            </tr>
        <?php endforeach; else: ?>
            <tr><td colspan="5">No failures</td></tr>
        <?php endif; ?>
    </table>
</body>
</html>


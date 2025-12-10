<?php

namespace Plugins\CrmChatbot\Models;

use CodeIgniter\Model;

class Chatbot_model extends Model
{
    protected $table      = 'rise_chatbot_queries';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = ['message', 'response', 'method_used', 'response_time_ms', 'query_success', 'user_id', 'created_at'];

    public function log_query(array $data)
    {
        $data['created_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');
        return $this->insert($data);
    }

    public function stats_summary()
    {
        $builder = $this->builder();
        return $builder->select('method_used, COUNT(*) as count, AVG(response_time_ms) as avg_ms, SUM(query_success) as success_count')
            ->groupBy('method_used')
            ->get()
            ->getResultArray();
    }

    public function pattern_hit_rate()
    {
        $builder = $this->builder();
        $total = $builder->countAllResults(false);
        $pattern = $builder->where('method_used', 'pattern')->countAllResults();
        return [$pattern, $total];
    }

    public function recent_failures(int $limit = 10)
    {
        return $this->builder()
            ->where('query_success', 0)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }
}


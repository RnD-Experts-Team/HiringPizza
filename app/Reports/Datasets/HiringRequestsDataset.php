<?php

declare(strict_types=1);

namespace App\Reports\Datasets;

use App\Reports\Contract\Column;
use App\Reports\Contract\ReportDataset;
use App\Reports\Options;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Hiring requests on the day they were made (the date the requests list filters
 * on). A request is `rejected` or `completed` once a decision finishes it, and
 * `pending` before, even if some were hired (HiringRequest::workflowStatus() is
 * the same rule). The number hired adds up all its decisions. Candidate names, phones, emails,
 * the requester and the notes are not offered, only how many candidates there are.
 */
class HiringRequestsDataset extends ReportDataset
{
    public const KEY = 'hiring.hiring_requests';

    private const SUMS = ['sum', 'avg', 'min', 'max'];

    public function label(): string
    {
        return 'Hiring requests';
    }

    public function grain(): array
    {
        return ['store', 'date'];
    }

    public function columns(): array
    {
        return [
            new Column('store', 'Store', 'string', 'stores.store_number', groupable: true),
            new Column('date', 'Request date', 'date', 'DATE(hiring_requests.created_at)', groupable: true),
            new Column('status', 'Status', 'enum', "CASE WHEN decision_totals.rejected = 1 THEN 'rejected' WHEN decision_totals.finished_at IS NOT NULL THEN 'completed' ELSE 'pending' END", options: Options::values(['pending', 'rejected', 'completed']), groupable: true),
            new Column('desired_start_date', 'Desired start date', 'date', 'hiring_requests.desired_start_date', groupable: true),
            new Column('employees_needed', 'Employees needed', 'integer', 'hiring_requests.employees_needed', measure: true, aggregations: self::SUMS),
            new Column('positions_requested', 'Shift positions requested', 'integer', 'COALESCE(position_totals.positions, 0)', measure: true, aggregations: self::SUMS),
            new Column('candidates', 'Candidates', 'integer', 'COALESCE(candidate_totals.candidates, 0)', measure: true, aggregations: self::SUMS),
            new Column('number_hired', 'Number hired', 'integer', 'COALESCE(decision_totals.hired, 0)', measure: true, aggregations: self::SUMS),
            new Column('count', 'Hiring requests', 'integer', 'hiring_requests.id', filterable: false, measure: true, aggregations: ['count']),
        ];
    }

    public function baseQuery(): Builder
    {
        $candidates = DB::table('hiring_request_candidates')
            ->groupBy('hiring_request_id')
            ->selectRaw('hiring_request_id, COUNT(*) as candidates');
        $positions = DB::table('hiring_request_positions')
            ->groupBy('hiring_request_id')
            ->selectRaw('hiring_request_id, COUNT(*) as positions');

        $decisions = DB::table('hiring_request_decisions')
            ->groupBy('hiring_request_id')
            ->selectRaw("hiring_request_id, SUM(number_hired) as hired, MAX(completed_at) as finished_at, MAX(CASE WHEN decision = 'rejected' THEN 1 ELSE 0 END) as rejected");

        return DB::table('hiring_requests')
            ->join('stores', 'stores.id', '=', 'hiring_requests.store_id')
            ->leftJoinSub($candidates, 'candidate_totals', 'candidate_totals.hiring_request_id', '=', 'hiring_requests.id')
            ->leftJoinSub($positions, 'position_totals', 'position_totals.hiring_request_id', '=', 'hiring_requests.id')
            ->leftJoinSub($decisions, 'decision_totals', 'decision_totals.hiring_request_id', '=', 'hiring_requests.id');
    }

    public function storeColumn(): string
    {
        return 'hiring_requests.store_id';
    }

    public function dateColumn(): ?string
    {
        return 'DATE(hiring_requests.created_at)';
    }
}

<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeStatusHistory;
use App\Models\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;

class EmployeeQueryService
{
    public function indexGlobal(array $storeIds, array $filters): LengthAwarePaginator
    {
        $query = Employee::query()->with(['latestStore.store', 'latestStatus.store']);
        $this->addPreviousStatusSelect($query);

        if (!empty($storeIds)) {
            $query->whereHas('stores', function (Builder $q) use ($storeIds) {
                $q->whereIn('store_id', $storeIds);
                $this->constrainToLatestEffective($q, 'employee_stores');
            });
        }

        $this->applyFilters($query, $filters);
        $this->applySorting($query, $filters);

        $perPage = min((int) ($filters['per_page'] ?? 25), 100);

        if ($this->queryContainsSsnSearch($filters)) {
            return $this->paginateWithInMemoryQFilter($query, $filters, $perPage);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function index(Store $store, array $filters): LengthAwarePaginator
    {
        $query = Employee::query()
            ->with(['latestStatus.store'])
            ->whereHas('stores', function (Builder $q) use ($store) {
                $q->where('store_id', $store->id);
                $this->constrainToLatestEffective($q, 'employee_stores');
            });
        $this->addPreviousStatusSelect($query);

        $this->applyFilters($query, $filters);
        $this->applySorting($query, $filters);

        $perPage = min((int) ($filters['per_page'] ?? 25), 100);

        if ($this->queryContainsSsnSearch($filters)) {
            return $this->paginateWithInMemoryQFilter($query, $filters, $perPage);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            ->when($filters['employee_id'] ?? null, fn(Builder $q, $v) => $q->where('id', $v))
            ->when($filters['gender'] ?? null, fn(Builder $q, $v) => $q->where('gender', $v))
            ->when($filters['employment_type'] ?? null, fn(Builder $q, $v) => $q->where('employment_type', $v))
            ->when($filters['created_from'] ?? null, fn(Builder $q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['created_to'] ?? null, fn(Builder $q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($filters['updated_from'] ?? null, fn(Builder $q, $v) => $q->whereDate('updated_at', '>=', $v))
            ->when($filters['updated_to'] ?? null, fn(Builder $q, $v) => $q->whereDate('updated_at', '<=', $v));

        if (!empty($filters['q'])) {
            $tokens = preg_split('/\s+/', trim((string) $filters['q'])) ?: [];
            $textTokens = array_values(array_filter($tokens, fn(string $token) => preg_match('/[A-Za-z]/', $token) === 1));

            foreach ($textTokens as $token) {
                $query->where(function (Builder $q) use ($token) {
                    $q->where('first_name', 'like', "%{$token}%")
                        ->orWhere('middle_name', 'like', "%{$token}%")
                        ->orWhere('last_name', 'like', "%{$token}%")
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$token}%"])
                        ->orWhereRaw("CONCAT(first_name, ' ', middle_name, ' ', last_name) like ?", ["%{$token}%"]);
                });
            }
        }

        $query
            ->when($filters['status'] ?? null, function (Builder $q, $v) {
                $q->whereHas('statusHistories', function (Builder $s) use ($v) {
                    $this->constrainToLatestEffective($s, 'employee_status_histories');
                    $s->where('status', $v);
                });
            })
            ->when($filters['status_in'] ?? null, function (Builder $q, $v) {
                $q->whereHas('statusHistories', function (Builder $s) use ($v) {
                    $this->constrainToLatestEffective($s, 'employee_status_histories');
                    $s->whereIn('status', $v);
                });
            })
            ->when($filters['position_id'] ?? null, function (Builder $q, $v) {
                $q->whereHas('positions', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_positions');
                    $p->where('position_id', $v);
                });
            })
            ->when($filters['position_ids'] ?? null, function (Builder $q, $v) {
                $q->whereHas('positions', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_positions');
                    $p->whereIn('position_id', $v);
                });
            })
            ->when($filters['marital_id'] ?? null, function (Builder $q, $v) {
                $q->whereHas('maritals', function (Builder $m) use ($v) {
                    $this->constrainToLatestEffective($m, 'employee_maritals', 'emp_id');
                    $m->where('marital_id', $v);
                });
            })
            ->when($filters['id_type_id'] ?? null, fn(Builder $q, $v) => $q->whereHas('ids', fn(Builder $i) => $i->where('id_type_id', $v)))
            ->when($filters['attachment_type_id'] ?? null, fn(Builder $q, $v) => $q->whereHas('attachments', fn(Builder $a) => $a->where('type_id', $v)))
            ->when($filters['day_of_week'] ?? null, fn(Builder $q, $v) => $q->whereHas('availabilityDays', fn(Builder $a) => $a->where('day_of_week', $v)))
            ->when($filters['shift_type'] ?? null, fn(Builder $q, $v) => $q->whereHas('availabilityDays', fn(Builder $a) => $a->where('shift_type', $v)))
            ->when($filters['base_pay_min'] ?? null, function (Builder $q, $v) {
                $q->whereHas('payHistories', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_pay_histories');
                    $p->where('base_pay', '>=', $v);
                });
            })
            ->when($filters['base_pay_max'] ?? null, function (Builder $q, $v) {
                $q->whereHas('payHistories', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_pay_histories');
                    $p->where('base_pay', '<=', $v);
                });
            })
            ->when($filters['performance_pay_min'] ?? null, function (Builder $q, $v) {
                $q->whereHas('payHistories', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_pay_histories');
                    $p->where('performance_pay', '>=', $v);
                });
            })
            ->when($filters['performance_pay_max'] ?? null, function (Builder $q, $v) {
                $q->whereHas('payHistories', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_pay_histories');
                    $p->where('performance_pay', '<=', $v);
                });
            })
            ->when($filters['effective_pay_from'] ?? null, function (Builder $q, $v) {
                $q->whereHas('payHistories', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_pay_histories');
                    $p->whereDate('effective_date', '>=', $v);
                });
            })
            ->when($filters['effective_pay_to'] ?? null, function (Builder $q, $v) {
                $q->whereHas('payHistories', function (Builder $p) use ($v) {
                    $this->constrainToLatestEffective($p, 'employee_pay_histories');
                    $p->whereDate('effective_date', '<=', $v);
                });
            })
            ->when($filters['birth_from'] ?? null, fn(Builder $q, $v) => $q->whereHas('obsession', fn(Builder $o) => $o->whereDate('birth_date', '>=', $v)))
            ->when($filters['birth_to'] ?? null, fn(Builder $q, $v) => $q->whereHas('obsession', fn(Builder $o) => $o->whereDate('birth_date', '<=', $v)))
            ->when($filters['race'] ?? null, fn(Builder $q, $v) => $q->whereHas('obsession', fn(Builder $o) => $o->where('race', $v)))
            ->when($filters['religion'] ?? null, fn(Builder $q, $v) => $q->whereHas('obsession', fn(Builder $o) => $o->where('religion', $v)))
            ->when($filters['account_type'] ?? null, function (Builder $q, $v) {
                $q->whereHas('financialInfos', function (Builder $f) use ($v) {
                    $this->constrainToLatestEffective($f, 'employee_financial_infos');
                    $f->where('account_type', $v);
                });
            })
            ->when(($filters['has_primary_email'] ?? null) !== null, fn(Builder $q, $v) => $q->whereHas('contacts', fn(Builder $c) => $c->where('contact_type', 'email')->where('is_primary', (bool) $v)))
            ->when(($filters['has_primary_phone'] ?? null) !== null, fn(Builder $q, $v) => $q->whereHas('contacts', fn(Builder $c) => $c->where('contact_type', 'phone')->where('is_primary', (bool) $v)));

        if (($filters['is_active'] ?? null) !== null) {
            $query->whereHas('statusHistories', function (Builder $q) use ($filters) {
                $this->constrainToLatestEffective($q, 'employee_status_histories');
                if ((bool) $filters['is_active']) {
                    $q->whereNotIn('status', ['resigned', 'terminated']);
                } else {
                    $q->whereIn('status', ['resigned', 'terminated']);
                }
            });
        }
    }

    /**
     * The status before the current one (second-latest by effective_date, id),
     * so the list can show "Hired → Terminated". Null when there is only one.
     */
    private function addPreviousStatusSelect(Builder $query): void
    {
        $previous = fn (string $column) => EmployeeStatusHistory::query()
            ->select($column)
            ->whereColumn('employee_status_histories.employee_id', 'employees.id')
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->offset(1)
            ->limit(1);

        $query->select('employees.*')->addSelect([
            'previous_status' => $previous('status'),
            'previous_status_date' => $previous('effective_date'),
        ]);
    }

    /**
     * Sort by the effective_date of the current status (same "latest" rule).
     */
    private function orderByLatestStatusDate(Builder $query, string $sortDir): void
    {
        $query->orderBy(
            EmployeeStatusHistory::query()
                ->select('effective_date')
                ->whereColumn('employee_status_histories.employee_id', 'employees.id')
                ->orderByDesc('effective_date')
                ->orderByDesc('id')
                ->limit(1),
            $sortDir
        )->orderBy('employees.id', $sortDir);
    }

    private function constrainToLatestEffective(Builder $query, string $table, string $employeeKey = 'employee_id'): void
    {
        $query->whereRaw(
            "{$table}.id = (select latest.id from {$table} as latest where latest.{$employeeKey} = {$table}.{$employeeKey} order by latest.effective_date desc, latest.id desc limit 1)"
        );
    }

    private function applySorting(Builder $query, array $filters): void
    {
        $sortBy = $filters['sort_by'] ?? 'id';
        $sortDir = strtolower($filters['sort_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        if ($sortBy === 'status_date') {
            $this->orderByLatestStatusDate($query, $sortDir);

            return;
        }

        $allowed = [
            'id',
            'first_name',
            'last_name',
            'created_at',
            'updated_at',
            'employment_type',
            'gender',
        ];

        if (!in_array($sortBy, $allowed, true)) {
            $sortBy = 'id';
        }

        $query->orderBy($sortBy, $sortDir);
    }

    private function queryContainsSsnSearch(array $filters): bool
    {
        $q = trim((string) ($filters['q'] ?? ''));

        if ($q === '') {
            return false;
        }

        $digits = preg_replace('/\D+/', '', $q);

        return strlen($digits) >= 4;
    }

    private function paginateWithInMemoryQFilter(Builder $query, array $filters, int $perPage): LengthAwarePaginator
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $qDigits = preg_replace('/\D+/', '', $q);

        $collection = $query->get()->filter(function (Employee $employee) use ($qDigits): bool {
            $candidate = preg_replace('/\D+/', '', (string) $employee->ssn);

            if ($qDigits === '') {
                return true;
            }

            if (strlen($qDigits) >= 9) {
                return $candidate === $qDigits;
            }

            if (strlen($qDigits) === 4) {
                return str_ends_with($candidate, $qDigits);
            }

            if (!str_contains($candidate, $qDigits)) {
                return false;
            }

            return true;
        })->values();

        $page = max((int) request()->query('page', 1), 1);
        $items = $collection->forPage($page, $perPage)->values();

        return new Paginator(
            $items,
            $collection->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ]
        );
    }
}

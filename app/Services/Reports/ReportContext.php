<?php

namespace App\Services\Reports;

/** Who is asking, for what period, and which optional filter: everything a report builder needs, no framework types. */
final class ReportContext
{
    public function __construct(
        public readonly string $userId,
        public readonly bool $isAdmin,
        public readonly bool $isBroadcaster,
        public readonly bool $isAdvertiser,
        public readonly ReportPeriod $period,
        public readonly ?string $leagueId = null,
        // Admin flavours: finance admins see money reports, content admins see content reports, super admins see both.
        public readonly bool $isSuperAdmin = false,
        public readonly bool $isFinanceAdmin = false,
        public readonly bool $isContentAdmin = false,
    ) {}

    /** May this user see revenue / earnings figures? Content admins may not. */
    public function canSeeMoney(): bool
    {
        return ! $this->isAdmin || $this->isSuperAdmin || $this->isFinanceAdmin;
    }

    /**
     * SQL + bindings that limit a query on `matches` (alias $m) to what this user may see:
     * everything for admins, matches they authored for broadcasters.
     *
     * @return array{0:string,1:array<int,string>}
     */
    public function matchScope(string $m = 'm'): array
    {
        if ($this->isAdmin) {
            return ['', []];
        }

        return [" AND {$m}.author_id = ?", [$this->userId]];
    }

    /** @return array{0:string,1:array<int,string>} */
    public function leagueFilter(string $m = 'm'): array
    {
        return $this->leagueId ? [" AND {$m}.league_id = ?", [$this->leagueId]] : ['', []];
    }

    public function scopeLabel(): string
    {
        return $this->isAdmin ? 'platform' : 'mine';
    }
}

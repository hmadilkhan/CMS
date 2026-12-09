@include('operations.partials.index-styles')
<style>
    .sqq-badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
    .sqq-badge.started { background: #f1f5f9; color: #475569; border-color: #e2e8f0; }
    .sqq-badge.submitted { background: #fff7ed; color: #9a3412; border-color: #fed7aa; }
    .sqq-badge.contacted { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
    .sqq-badge.converted { background: #ecfdf3; color: #166534; border-color: #bbf7d0; }
    .sqq-badge.closed { background: #fef2f2; color: #991b1b; border-color: #fecaca; }
    .sqq-sub { color: #64748b; font-size: 12px; }
    .sqq-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; }
    .sqq-filters a { text-decoration: none; }
    .sqq-dl { display: grid; grid-template-columns: 200px 1fr; gap: 6px 14px; margin: 0; font-size: 14px; }
    .sqq-dl dt { color: #64748b; font-weight: 600; }
    .sqq-dl dd { margin: 0; }
    .sqq-map { width: 100%; height: 360px; border-radius: 12px; background: #e5e7eb; }
    .sqq-lines td:last-child, .sqq-lines th:last-child { text-align: right; }
</style>

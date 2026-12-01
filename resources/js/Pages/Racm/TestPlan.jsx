import Checkbox from '@/Components/Checkbox';
import EmptyState from '@/Components/EmptyState';
import FilterBar from '@/Components/FilterBar';
import InputLabel from '@/Components/InputLabel';
import PageHeader from '@/Components/PageHeader';
import Pagination from '@/Components/Pagination';
import PrimaryButton from '@/Components/PrimaryButton';
import SelectInput from '@/Components/SelectInput';
import StatCard from '@/Components/StatCard';
import StatusBadge from '@/Components/StatusBadge';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate } from '@/utils';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

/** CR-05 phase 4: which in-scope controls nobody is due to test. */
export default function TestPlan({
    rows = { data: [], links: [] },
    filters = {},
    counts = {},
    gaps = {},
    scopes = {},
    frequencies = [],
    can = {},
}) {
    const { errors } = usePage().props;
    const [picked, setPicked] = useState([]);
    const [frequency, setFrequency] = useState('');
    const [busy, setBusy] = useState(false);
    const current = Array.isArray(filters) ? {} : filters;
    const plannable = rows.data.filter((r) => !r.checklist).map((r) => r.id);
    // Never a control a filter has since hidden.
    const chosen = picked.filter((id) => plannable.includes(id));
    const all = plannable.length > 0 && plannable.every((id) => chosen.includes(id));
    const returning = chosen.length === 1 && rows.data.find((r) => r.id === chosen[0])?.status === 'Active';

    const plan = (e) => {
        e.preventDefault();
        router.post(
            route('icfr.test-plan.store'),
            { control_ids: chosen, test_frequency: frequency },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => setPicked([]),
            },
        );
    };

    return (
        <AuthenticatedLayout header="ICFR Test Plan">
            <Head title="ICFR test plan" />

            <PageHeader
                title="ICFR test plan"
                subtitle="Controls on the matrix or marked as ICFR, and what stops each from being tested"
            />

            <div className="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-5">
                {Object.entries(gaps).map(([key, label]) => (
                    <StatCard
                        key={key}
                        title={label}
                        value={counts[key] ?? 0}
                        subtitle={`of ${counts.total ?? 0}`}
                        tone={counts[key] > 0 ? 'amber' : 'emerald'}
                        href={route('icfr.test-plan.index', { ...current, gap: key, page: undefined })}
                    />
                ))}
            </div>

            <FilterBar
                route="icfr.test-plan.index"
                currentFilters={current}
                searchPlaceholder="Control"
                filters={[
                    { name: 'search', type: 'search', label: 'Search' },
                    { name: 'scope', type: 'select', label: 'Scope', options: Object.entries(scopes).map(([value, label]) => ({ value, label })) },
                    { name: 'gap', type: 'select', label: 'Missing', options: Object.entries(gaps).map(([value, label]) => ({ value, label })) },
                ]}
            />

            {can.plan && chosen.length > 0 && (
                <form onSubmit={plan} className="card mb-5">
                    <div className="card-body flex flex-wrap items-end gap-4">
                        <div className="w-56">
                            <InputLabel htmlFor="frequency" value={`Test ${chosen.length} control(s)`} />
                            <SelectInput id="frequency" value={frequency} onChange={(e) => setFrequency(e.target.value)}>
                                <option value="">Choose how often</option>
                                {frequencies.map((f) => (
                                    <option key={f}>{f}</option>
                                ))}
                            </SelectInput>
                        </div>
                        <PrimaryButton disabled={busy || !frequency}>Set test frequency</PrimaryButton>
                        <p className="max-w-xl text-sm text-[var(--color-text-secondary)]">
                            {returning
                                ? 'This control is active, so changing it sends it back for approval.'
                                : 'No test is created now. The scheduler creates each one when the control is active and its period starts.'}
                        </p>
                        {(errors?.control_ids || errors?.test_frequency) && (
                            <p className="w-full text-sm text-red-700">{errors.control_ids ?? errors.test_frequency}</p>
                        )}
                    </div>
                </form>
            )}

            <div className="card">
                {rows.data.length === 0 ? (
                    <EmptyState title={Object.keys(current).length > 0 ? 'No control matches these filters.' : 'No control is on the matrix or marked as ICFR.'} />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {can.plan && (
                                        <th style={{ width: '2.5rem' }}>
                                            <Checkbox
                                                aria-label="Choose every control on this page"
                                                checked={all}
                                                onChange={() => setPicked(all ? [] : plannable)}
                                            />
                                        </th>
                                    )}
                                    <th>Control</th>
                                    <th>Runs / tested</th>
                                    <th>Test script</th>
                                    <th>Last test</th>
                                    <th>Next test</th>
                                    <th>Missing</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.data.map((row) => (
                                    <tr key={row.id}>
                                        {can.plan && (
                                            <td>
                                                <Checkbox
                                                    aria-label={`Choose ${row.control_ref}`}
                                                    disabled={row.checklist}
                                                    checked={chosen.includes(row.id)}
                                                    onChange={() =>
                                                        setPicked(chosen.includes(row.id) ? chosen.filter((id) => id !== row.id) : [...chosen, row.id])
                                                    }
                                                />
                                            </td>
                                        )}
                                        <td>
                                            <span className="flex items-center gap-2">
                                                <span className="font-mono text-xs text-gray-500">{row.control_ref}</span>
                                                <StatusBadge status={row.status} />
                                                {row.is_key_control && <span className="text-xs text-gray-500">Key</span>}
                                            </span>
                                            <Link href={route('controls.show', row.id)} className="hover:underline">
                                                {row.title}
                                            </Link>
                                            <span className="block text-xs text-gray-500">{row.accounts.join(', ') || 'No account'}</span>
                                        </td>
                                        <td className="text-sm">
                                            {row.runs ?? '—'}
                                            <span className={`block text-xs ${row.rhythm || row.checklist ? 'text-gray-500' : 'text-amber-700'}`}>
                                                {row.checklist ? 'Tested through its checklist' : row.rhythm ? `Tested ${row.test_frequency ?? 'as it runs'}` : 'No test frequency'}
                                            </span>
                                        </td>
                                        <td className="text-sm">
                                            {row.script ? (
                                                can.scripts ? (
                                                    <Link href={route('test-scripts.show', row.script.id)} className="hover:underline">
                                                        {row.script.title}
                                                    </Link>
                                                ) : (
                                                    row.script.title
                                                )
                                            ) : row.script_pending ? (
                                                'Waiting for approval'
                                            ) : can.scripts && !row.checklist ? (
                                                <Link href={route('test-scripts.create', { control_id: row.id })} className="text-[var(--color-primary)] hover:underline">
                                                    Write script
                                                </Link>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="text-sm">
                                            {row.last ? (
                                                <Link href={route('test-instances.show', row.last.id)} className="hover:underline">
                                                    {row.last.period ?? row.last.reference}
                                                    <span className="block text-xs text-gray-500">to {formatDate(row.last.period_end)}</span>
                                                </Link>
                                            ) : (
                                                'Never'
                                            )}
                                        </td>
                                        <td className="text-sm">
                                            {row.next ? (
                                                <Link href={route('test-instances.show', row.next.id)} className="hover:underline">
                                                    {row.next.reference}
                                                    <span className="block text-xs text-gray-500">due {formatDate(row.next.due)}</span>
                                                </Link>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="text-xs text-amber-700">{row.gaps.map((g) => gaps[g]).join(', ') || <span className="text-green-700">Nothing</span>}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination paginator={rows} />
            </div>
        </AuthenticatedLayout>
    );
}

import InputLabel from '@/Components/InputLabel';
import PageHeader from '@/Components/PageHeader';
import Pagination from '@/Components/Pagination';
import SelectInput from '@/Components/SelectInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate, formatDateTime } from '@/utils';
import { Head, router } from '@inertiajs/react';
import { Download } from 'lucide-react';

function Rows({ title, rows }) {
    if (rows.length === 0) return null;

    return (
        <div className="mt-4">
            <h3 className="text-sm font-semibold">
                {title} ({rows.length})
            </h3>
            <ul className="mt-1 space-y-1 text-sm">
                {rows.map((row, i) => (
                    <li key={i}>
                        <span className="font-mono">{row.ref || 'No process number'}</span>
                        <span className="text-gray-500"> {[row.account, row.control, row.risk].filter(Boolean).join(' · ')}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Comparison({ from, result }) {
    const same = result.added.length + result.removed.length + result.changed.length === 0;

    return (
        <div className="mt-4">
            <p className="text-sm">
                From {from} to {result.label}: {result.added.length} added, {result.removed.length} removed, {result.changed.length} changed,{' '}
                {result.unchanged} unchanged.
            </p>
            {!result.ratings_compared && (
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    Design and operating effectiveness are not compared: one side is what the client stated, the other is this platform&rsquo;s rating.
                </p>
            )}
            {result.unmatched > 0 && (
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{result.unmatched} row(s) have no process number and are not compared.</p>
            )}
            {same && <p className="mt-3 text-sm text-gray-500">No differences.</p>}

            {result.changed.length > 0 && (
                <div className="mt-4 overflow-x-auto">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th style={{ width: '8rem' }}>Process</th>
                                <th style={{ width: '12rem' }}>Field</th>
                                <th>Was</th>
                                <th>Is</th>
                            </tr>
                        </thead>
                        <tbody>
                            {result.changed.flatMap((row, i) =>
                                row.fields.map((field, j) => (
                                    <tr key={`${i}-${j}`}>
                                        <td className="font-mono text-sm">{j === 0 ? row.ref : ''}</td>
                                        <td>{field.label}</td>
                                        <td className="whitespace-pre-line text-sm">{field.from || '—'}</td>
                                        <td className="whitespace-pre-line text-sm">{field.to || '—'}</td>
                                    </tr>
                                )),
                            )}
                        </tbody>
                    </table>
                </div>
            )}
            <Rows title="Added" rows={result.added} />
            <Rows title="Removed" rows={result.removed} />
        </div>
    );
}

/** CR-05 phase 4: one frozen batch, and what has changed since. */
export default function Snapshot({ snapshot, lines, others = [], with: compared = null, comparison = null, can = {} }) {
    const compare = (value) =>
        router.get(route('racm.snapshots.show', snapshot.id), value ? { with: value } : {}, { preserveScroll: true, preserveState: true });

    return (
        <AuthenticatedLayout header="Auditor Snapshots">
            <Head title={snapshot.reference} />

            <PageHeader
                title={snapshot.name}
                subtitle={[
                    snapshot.reference,
                    `${snapshot.lines_count} row(s)`,
                    snapshot.auditor ? `sent to ${snapshot.auditor}` : 'auditor not recorded',
                    snapshot.sent_on ? formatDate(snapshot.sent_on) : 'date not recorded',
                ].join(' · ')}
                breadcrumbs={[{ label: 'Auditor snapshots', href: route('racm.snapshots.index') }, { label: snapshot.reference }]}
                actions={
                    can.export && (
                        <a href={route('racm.snapshots.export', snapshot.id)} className="btn-secondary">
                            <Download className="me-1.5 h-4 w-4" aria-hidden="true" />
                            Export to Excel
                        </a>
                    )
                }
            />

            <div className="card mb-5">
                <div className="card-body">
                    <p className="text-sm text-[var(--color-text-secondary)]">
                        Kept {formatDateTime(snapshot.created_at)}
                        {snapshot.created_by && ` by ${snapshot.created_by}`}
                        {snapshot.filtered && ' · part of the matrix'}
                        {snapshot.source === 'workbook' && ' · ratings are as the client stated them, not tested here'}
                    </p>
                    {snapshot.notes && <p className="mt-2 whitespace-pre-line text-sm">{snapshot.notes}</p>}

                    <div className="mt-4 max-w-md">
                        <InputLabel htmlFor="compare" value="Compare with" />
                        <SelectInput id="compare" value={compared ?? ''} onChange={(e) => compare(e.target.value)}>
                            <option value="">Nothing</option>
                            <option value="live">The matrix today</option>
                            {others.map((o) => (
                                <option key={o.id} value={o.id}>
                                    {o.reference} {o.name}
                                </option>
                            ))}
                        </SelectInput>
                    </div>
                    {comparison && <Comparison from={`${snapshot.reference} ${snapshot.name}`} result={comparison} />}
                </div>
            </div>

            <div className="card">
                <div className="overflow-x-auto">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th style={{ width: '8rem' }}>Process</th>
                                <th>Account</th>
                                <th>Risk</th>
                                <th>Control</th>
                                <th>Frequency</th>
                                <th>Design / operating</th>
                            </tr>
                        </thead>
                        <tbody>
                            {lines.data.map((line) => (
                                <tr key={line.id}>
                                    <td className="font-mono text-sm">{line.process_ref || '—'}</td>
                                    <td>{line.fields.fsli || '—'}</td>
                                    <td>{line.fields.risk_name || '—'}</td>
                                    <td>
                                        <span className="block font-mono text-xs text-gray-500">{line.fields.control_number}</span>
                                        <span className="whitespace-pre-line">{line.fields.description || '—'}</span>
                                    </td>
                                    <td>{line.fields.frequency || '—'}</td>
                                    <td className="text-sm">{[line.fields.design || '—', line.fields.operating || '—'].join(' / ')}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pagination paginator={lines} />
            </div>
        </AuthenticatedLayout>
    );
}

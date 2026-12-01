import Checkbox from '@/Components/Checkbox';
import ConfirmDialog from '@/Components/ConfirmDialog';
import DataTable from '@/Components/DataTable';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PageHeader from '@/Components/PageHeader';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import SelectInput from '@/Components/SelectInput';
import StatCard from '@/Components/StatCard';
import StatusBadge from '@/Components/StatusBadge';
import TabBar from '@/Components/TabBar';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate, formatDateTime } from '@/utils';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, Upload } from 'lucide-react';
import { useState } from 'react';

const OUTCOMES = {
    added: ['New', 'bg-blue-100 text-blue-700'],
    changed: ['Changed', 'bg-yellow-100 text-yellow-800'],
    review: ['Needs review', 'bg-purple-100 text-purple-700'],
    unchanged: ['Unchanged', 'bg-gray-100 text-gray-700'],
    blocked: ['Blocked', 'bg-red-100 text-red-700'],
};

const CHOICE_LABELS = {
    master: 'Use Consolidated',
    other: 'Use Consolidated - Sent',
    not_tested: 'Not Tested, note both',
};

const ROWS_PER_PAGE = 50;

function Outcome({ value }) {
    const [label, tone] = OUTCOMES[value] ?? [value, 'bg-gray-100 text-gray-700'];

    return <span className={`badge ${tone}`}>{label}</span>;
}

function Reference({ row }) {
    return (
        <div className="whitespace-nowrap">
            <p className="font-mono text-sm">{row.process_ref || '—'}</p>
            <p className="text-xs text-gray-500">
                {row.sheet} row {row.row_no}
            </p>
        </div>
    );
}

function Lines({ items, className = '' }) {
    return (
        <ul className={`space-y-1 text-sm ${className}`}>
            {items.map((item, i) => (
                <li key={i}>{item}</li>
            ))}
        </ul>
    );
}

/** CR-05 phase 2: upload → review → commit. Nothing is written before commit. */
export default function Import({ imports = [], pending = null, entities = [], labels = {} }) {
    const { errors } = usePage().props;
    const form = useForm({ file: null, entity_ids: [], include_comments: false });
    const [tab, setTab] = useState(null);
    const [page, setPage] = useState(1);
    const [confirming, setConfirming] = useState(null);
    const [busy, setBusy] = useState(false);
    const [scoping, setScoping] = useState(null);
    const [describing, setDescribing] = useState(null);

    const upload = (e) => {
        e.preventDefault();
        form.post(route('racm.import.store'), { forceFormData: true, onSuccess: () => form.reset('file') });
    };

    const toggleEntity = (id) =>
        form.setData(
            'entity_ids',
            form.data.entity_ids.includes(id)
                ? form.data.entity_ids.filter((e) => e !== id)
                : [...form.data.entity_ids, id],
        );

    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusy(true),
        onFinish: () => {
            setBusy(false);
            setConfirming(null);
        },
    };

    const decide = (row, payload) => router.patch(route('racm.import.decide', [pending.id, row.id]), payload, options);
    const open = pending?.status === 'Dry Run';
    const limits = pending?.account_entities ?? {};
    const choices = pending?.entity_options ?? [];
    const limited = (pending?.diff ?? []).filter((d) => d.added > 0 && limits[d.key]).length;

    const undescribed = (pending?.auditor_tabs ?? []).filter((t) => !t.held && (!t.auditor || !t.sent_on)).length;

    const saveTab = (e) => {
        e.preventDefault();
        router.patch(route('racm.import.tabs', pending.id), describing, { ...options, onSuccess: () => setDescribing(null) });
    };

    const saveScope = () =>
        router.patch(
            route('racm.import.scope', pending.id),
            { account: scoping.key, entity_ids: scoping.ids },
            { ...options, onSuccess: () => setScoping(null) },
        );

    const accountEntities = (d) => {
        if (d.added === 0) {
            return <span className="text-gray-500">No new controls</span>;
        }

        const names = choices.filter((e) => limits[d.key]?.includes(e.id)).map((e) => e.legal_name);

        return (
            <div className="text-sm">
                {limits[d.key] ? names.join(', ') : 'All'}
                {open && (
                    <button
                        type="button"
                        disabled={busy}
                        aria-label={`Change the legal entities for ${d.fsli}`}
                        className="ms-2 text-[var(--color-primary)] hover:underline"
                        onClick={() =>
                            setScoping({ key: d.key, fsli: d.fsli, ids: limits[d.key] ?? choices.map((e) => e.id) })
                        }
                    >
                        Change
                    </button>
                )}
            </div>
        );
    };
    const rows = pending?.rows ?? [];

    const blocked = rows.filter((r) => r.blockers?.length > 0);
    const conflicts = rows.flatMap((r) => (r.conflicts ?? []).map((c) => ({ ...c, id: `${r.id}-${c.field}`, row: r })));
    const changed = rows.filter((r) => r.changes?.length > 0 || r.outcome === 'review');
    const notes = rows.filter((r) => r.warnings?.length > 0 || r.missing?.length > 0);
    const defaults = conflicts.filter((c) => c.by === 'default').length;

    const tabs = [
        { name: 'accounts', label: 'By account', count: pending?.diff?.length },
        { name: 'blocked', label: 'Blocked', count: blocked.length },
        { name: 'conflicts', label: 'Conflicts', count: conflicts.length },
        { name: 'changes', label: 'Changes', count: changed.length },
        { name: 'warnings', label: 'Warnings', count: notes.length + (pending?.warnings?.length ?? 0) },
        { name: 'rows', label: 'All rows', count: rows.length },
    ];
    const active = tab ?? (blocked.length > 0 ? 'blocked' : 'accounts');
    const show = (name) => {
        setTab(name);
        setPage(1);
    };

    const pages = Math.max(1, Math.ceil(rows.length / ROWS_PER_PAGE));

    return (
        <AuthenticatedLayout header="RACM Import">
            <Head title="Import the risk and control matrix" />

            <PageHeader
                title="Import the risk and control matrix"
                subtitle="Upload the workbook, review what would change, then commit. Nothing is written until you do."
            />

            <div className="card mb-5">
                <form onSubmit={upload} className="card-body">
                    <InputLabel htmlFor="file" value="RACM workbook (.xlsx)" />
                    <input
                        id="file"
                        type="file"
                        accept=".xlsx,.xlsm,.xls"
                        onChange={(e) => form.setData('file', e.target.files[0] ?? null)}
                        className="form-input mt-1"
                    />
                    <InputError message={form.errors.file} className="mt-1" />

                    {entities.length > 0 ? (
                        <fieldset className="mt-4">
                            <legend className="form-label">Legal entities this matrix covers</legend>
                            <p className="text-xs text-[var(--color-text-secondary)]">
                                Each new control is held once and scoped to the entities ticked here. Controls already in the
                                library keep their own scope. After the dry run you can limit an account to some of them.
                            </p>
                            <div className="mt-2 flex flex-wrap gap-x-6 gap-y-2">
                                {entities.map((entity) => (
                                    <label key={entity.id} className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={form.data.entity_ids.includes(entity.id)}
                                            onChange={() => toggleEntity(entity.id)}
                                        />
                                        {entity.legal_name}
                                    </label>
                                ))}
                            </div>
                            <InputError message={form.errors.entity_ids} className="mt-1" />
                        </fieldset>
                    ) : (
                        <p className="mt-4 text-sm text-amber-800">
                            No legal entities are registered, so imported controls will carry no entity scope.
                        </p>
                    )}

                    <label className="mt-4 flex items-start gap-2 text-sm">
                        <Checkbox
                            className="mt-0.5"
                            checked={form.data.include_comments}
                            onChange={(e) => form.setData('include_comments', e.target.checked)}
                        />
                        <span>
                            Add the workbook&rsquo;s cell comments to control notes
                            <span className="block text-xs text-[var(--color-text-secondary)]">
                                Comments may name staff and outside parties. Left unticked, they are not read or stored.
                            </span>
                        </span>
                    </label>

                    <div className="mt-4">
                        <PrimaryButton
                            disabled={
                                form.processing ||
                                !form.data.file ||
                                (entities.length > 0 && form.data.entity_ids.length === 0)
                            }
                        >
                            <Upload className="me-1.5 h-4 w-4" aria-hidden="true" />
                            {form.processing ? 'Reading the workbook…' : 'Stage a dry run'}
                        </PrimaryButton>
                    </div>
                </form>
            </div>

            {pending && (
                <div className="card mb-5">
                    <div className="card-body">
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <h2 className="text-lg font-semibold">
                                    {pending.reference} · {pending.source_name}
                                </h2>
                                <p className="text-sm text-[var(--color-text-secondary)]">
                                    {pending.source_company && <>Workbook names {pending.source_company} · </>}
                                    Entities: {pending.entities.length > 0 ? pending.entities.join(', ') : 'none'} · Comments{' '}
                                    {pending.include_comments ? 'added to notes' : 'not read'}
                                </p>
                                <p className="text-sm text-[var(--color-text-secondary)]">
                                    Tabs read:{' '}
                                    {pending.sheets
                                        .map((s) => `${s.name} (${s.rows}${s.hidden ? ', hidden' : ''})`)
                                        .join(' · ')}
                                </p>
                                {pending.auditor_tabs?.length > 0 && (
                                    <div className="mt-2 text-sm text-[var(--color-text-secondary)]">
                                        {pending.status === 'Committed' ? 'Auditor tabs kept as snapshots:' : 'Auditor tabs a commit keeps as snapshots:'}
                                        <ul className="mt-1 space-y-1">
                                            {pending.auditor_tabs.map((t) => (
                                                <li key={t.sheet}>
                                                    {t.id ? (
                                                        <Link href={route('racm.snapshots.show', t.id)} className="text-[var(--color-primary)] hover:underline">
                                                            {t.sheet}
                                                        </Link>
                                                    ) : (
                                                        t.sheet
                                                    )}{' '}
                                                    ({t.rows}) ·{' '}
                                                    {t.held ? (
                                                        `already held as ${t.held}`
                                                    ) : (
                                                        <>
                                                            {t.auditor ?? 'auditor not recorded'}, {t.sent_on ? formatDate(t.sent_on) : 'date not recorded'}
                                                            {open && (
                                                                <button
                                                                    type="button"
                                                                    aria-label={`Record who ${t.sheet} was sent to`}
                                                                    className="ms-2 text-[var(--color-primary)] hover:underline"
                                                                    onClick={() => setDescribing({ sheet: t.sheet, auditor: t.auditor ?? '', sent_on: t.sent_on ?? '' })}
                                                                >
                                                                    {t.auditor || t.sent_on ? 'Change' : 'Record'}
                                                                </button>
                                                            )}
                                                        </>
                                                    )}
                                                </li>
                                            ))}
                                        </ul>
                                        {open && undescribed > 0 && (
                                            <p className="mt-1 text-amber-800">
                                                A snapshot cannot be changed once committed. Record the auditor and date first if you know them.
                                            </p>
                                        )}
                                    </div>
                                )}
                                {pending.committed_at && (
                                    <p className="text-sm text-[var(--color-text-secondary)]">
                                        Committed {formatDateTime(pending.committed_at)}
                                        {pending.committed_by && ` by ${pending.committed_by}`}
                                    </p>
                                )}
                            </div>
                            <StatusBadge status={pending.status} />
                        </div>

                        <div className="mt-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
                            <StatCard
                                title="Matrix rows"
                                value={pending.rows_total}
                                subtitle={`${pending.controls_total} control(s) in the workbook`}
                                tone="blue"
                            />
                            <StatCard
                                title={open ? 'Would be added' : 'New rows'}
                                value={pending.rows_added}
                                subtitle={`${pending.controls_added} draft control(s), ${pending.risks_added} risk(s)`}
                                tone="emerald"
                            />
                            <StatCard
                                title="Changed"
                                value={pending.rows_changed + pending.rows_review}
                                subtitle={`${pending.rows_review} need review · ${pending.rows_unchanged} unchanged`}
                                tone="amber"
                            />
                            <StatCard
                                title="Blocked"
                                value={pending.rows_blocked}
                                subtitle={`${pending.rows_conflicting} conflicting · ${pending.rows_incomplete} incomplete`}
                                tone={pending.rows_blocked > 0 ? 'red' : 'slate'}
                            />
                        </div>

                        {open && pending.rows_blocked > 0 && (
                            <div className="mt-4 flex gap-2 rounded-lg bg-red-50 p-3 text-sm text-red-800">
                                <AlertTriangle className="h-4 w-4 shrink-0" aria-hidden="true" />
                                <p>
                                    {pending.rows_blocked} row(s) block this import. Correct the workbook and upload it again, or
                                    add the missing frequency alias and check again.
                                </p>
                            </div>
                        )}

                        {(errors?.import || pending.error) && (
                            <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{errors?.import ?? pending.error}</p>
                        )}

                        <div className="mt-6">
                            <TabBar tabs={tabs} active={active} onChange={show} />
                        </div>

                        {active === 'accounts' && (
                            <DataTable
                                columns={[
                                    { field: 'fsli', label: 'Account' },
                                    ...(choices.length > 1
                                        ? [{ field: 'key', label: 'Entities for new controls', width: '18rem', render: accountEntities }]
                                        : []),
                                    { field: 'rows', label: 'Rows', width: '5rem' },
                                    { field: 'added', label: 'New', width: '5rem' },
                                    { field: 'changed', label: 'Changed', width: '6rem' },
                                    { field: 'review', label: 'Review', width: '6rem' },
                                    { field: 'unchanged', label: 'Unchanged', width: '7rem' },
                                    { field: 'incomplete', label: 'Incomplete', width: '7rem' },
                                    { field: 'conflicting', label: 'Conflicting', width: '7rem' },
                                    { field: 'blocked', label: 'Blocked', width: '6rem' },
                                ]}
                                data={pending.diff.map((d) => ({ ...d, id: d.fsli }))}
                                emptyMessage="The workbook has no rows."
                            />
                        )}

                        {active === 'blocked' && (
                            <DataTable
                                columns={[
                                    { field: 'process_ref', label: 'Process', width: '12rem', render: (row) => <Reference row={row} /> },
                                    { field: 'risk_name', label: 'Risk' },
                                    {
                                        field: 'blockers',
                                        label: 'What blocks it',
                                        render: (row) => <Lines items={row.blockers} className="text-red-700" />,
                                    },
                                ]}
                                data={blocked}
                                emptyMessage="Nothing blocks this import."
                            />
                        )}

                        {active === 'conflicts' && (
                            <>
                                <p className="mb-3 text-sm text-[var(--color-text-secondary)]">
                                    The two tabs give different answers. Consolidated wins unless you choose otherwise, and a
                                    disputed operating result becomes Not Tested with both answers noted. Your choices and the
                                    defaults left in place are recorded.
                                </p>
                                <DataTable
                                    columns={[
                                        { field: 'process', label: 'Process', width: '12rem', render: (c) => <Reference row={c.row} /> },
                                        { field: 'label', label: 'Field', width: '9rem' },
                                        { field: 'master', label: 'Consolidated', render: (c) => <span className="whitespace-pre-line">{c.master}</span> },
                                        { field: 'other', label: 'Consolidated - Sent', render: (c) => <span className="whitespace-pre-line">{c.other}</span> },
                                        {
                                            field: 'choice',
                                            label: 'Import as',
                                            width: '16rem',
                                            render: (c) => (
                                                <>
                                                    {open ? (
                                                        <SelectInput
                                                            aria-label={`${c.row.process_ref} ${c.label}`}
                                                            value={c.choice}
                                                            disabled={busy}
                                                            onChange={(e) => decide(c.row, { choices: { [c.field]: e.target.value } })}
                                                        >
                                                            {c.options.map((o) => (
                                                                <option key={o} value={o}>
                                                                    {CHOICE_LABELS[o]}
                                                                </option>
                                                            ))}
                                                        </SelectInput>
                                                    ) : (
                                                        CHOICE_LABELS[c.choice]
                                                    )}
                                                    <p className="mt-1 text-xs text-gray-500">
                                                        {c.by === 'default'
                                                            ? 'Default'
                                                            : c.by === 'carried'
                                                              ? 'As chosen in the last import'
                                                              : 'Chosen'}
                                                    </p>
                                                </>
                                            ),
                                        },
                                    ]}
                                    data={conflicts}
                                    emptyMessage="The tabs agree."
                                />
                            </>
                        )}

                        {active === 'changes' && (
                            <DataTable
                                columns={[
                                    { field: 'process_ref', label: 'Process', width: '12rem', render: (row) => <Reference row={row} /> },
                                    {
                                        field: 'changes',
                                        label: 'What the workbook changes',
                                        render: (row) => (
                                            <ul className="space-y-2 text-sm">
                                                {row.changes.map((c) => (
                                                    <li key={c.field}>
                                                        <span className="font-medium">{c.label}</span>
                                                        {c.scope === 'stated' && (
                                                            <span className="text-gray-500"> (client-stated, recorded only)</span>
                                                        )}
                                                        <span className="block whitespace-pre-line text-gray-500 line-through">{c.from}</span>
                                                        <span className="block whitespace-pre-line">{c.to}</span>
                                                    </li>
                                                ))}
                                            </ul>
                                        ),
                                    },
                                    {
                                        field: 'warnings',
                                        label: 'Why it needs review',
                                        render: (row) =>
                                            row.outcome === 'review' ? <Lines items={row.warnings} /> : <Outcome value={row.outcome} />,
                                    },
                                    {
                                        field: 'action',
                                        label: 'On commit',
                                        width: '13rem',
                                        render: (row) =>
                                            open && row.can_apply ? (
                                                <SelectInput
                                                    aria-label={`${row.process_ref} on commit`}
                                                    value={row.action}
                                                    disabled={busy}
                                                    onChange={(e) => decide(row, { action: e.target.value })}
                                                >
                                                    <option value="apply">Apply the change</option>
                                                    <option value="keep">Keep ours</option>
                                                </SelectInput>
                                            ) : row.action === 'apply' ? (
                                                'Apply the change'
                                            ) : (
                                                'Keep ours'
                                            ),
                                    },
                                ]}
                                data={changed}
                                emptyMessage="No row already on the matrix would change."
                            />
                        )}

                        {active === 'warnings' && (
                            <>
                                {pending.warnings.length > 0 && (
                                    <ul className="mb-5 space-y-3">
                                        {pending.warnings.map((w, i) => (
                                            <li key={i} className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                                <p className="font-medium">{w.title}</p>
                                                {w.detail.length > 0 && <Lines items={w.detail} className="mt-1 max-h-48 overflow-y-auto" />}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <DataTable
                                    columns={[
                                        { field: 'process_ref', label: 'Process', width: '12rem', render: (row) => <Reference row={row} /> },
                                        {
                                            field: 'missing',
                                            label: 'Blank in the workbook',
                                            width: '16rem',
                                            render: (row) =>
                                                row.missing?.length > 0 ? row.missing.map((f) => labels[f] ?? f).join(', ') : '—',
                                        },
                                        { field: 'warnings', label: 'Warnings', render: (row) => <Lines items={row.warnings ?? []} /> },
                                    ]}
                                    data={notes}
                                    emptyMessage="No row carries a warning."
                                />
                            </>
                        )}

                        {active === 'rows' && (
                            <>
                                <DataTable
                                    columns={[
                                        { field: 'process_ref', label: 'Process', width: '12rem', render: (row) => <Reference row={row} /> },
                                        { field: 'fsli', label: 'Account' },
                                        { field: 'risk_name', label: 'Risk' },
                                        {
                                            field: 'control_number',
                                            label: 'Control #',
                                            width: '9rem',
                                            render: (row) =>
                                                row.control_id ? (
                                                    <Link
                                                        href={route('controls.show', row.control_id)}
                                                        className="font-mono text-[var(--color-primary)] hover:underline"
                                                    >
                                                        {row.control_number ?? 'Open'}
                                                    </Link>
                                                ) : (
                                                    <span className="font-mono">{row.control_number ?? '—'}</span>
                                                ),
                                        },
                                        { field: 'outcome', label: 'Outcome', width: '9rem', render: (row) => <Outcome value={row.outcome} /> },
                                    ]}
                                    data={rows.slice((page - 1) * ROWS_PER_PAGE, page * ROWS_PER_PAGE)}
                                />
                                {pages > 1 && (
                                    <div className="mt-3 flex items-center justify-end gap-3 text-sm">
                                        <SecondaryButton type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>
                                            Previous
                                        </SecondaryButton>
                                        <span>
                                            Page {page} of {pages}
                                        </span>
                                        <SecondaryButton type="button" disabled={page === pages} onClick={() => setPage(page + 1)}>
                                            Next
                                        </SecondaryButton>
                                    </div>
                                )}
                            </>
                        )}

                        {['Dry Run', 'Failed'].includes(pending.status) && (
                            <div className="mt-5 flex flex-wrap justify-end gap-2">
                                <SecondaryButton type="button" disabled={busy} onClick={() => setConfirming('discard')}>
                                    Discard
                                </SecondaryButton>
                                {open && (
                                    <>
                                        <SecondaryButton
                                            type="button"
                                            disabled={busy}
                                            onClick={() => router.post(route('racm.import.recheck', pending.id), {}, options)}
                                        >
                                            Check again
                                        </SecondaryButton>
                                        <PrimaryButton
                                            type="button"
                                            onClick={() => setConfirming('commit')}
                                            disabled={busy || !pending.is_committable}
                                        >
                                            Commit the import
                                        </PrimaryButton>
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            )}

            <div className="card">
                <div className="card-body pb-0">
                    <h2 className="text-lg font-semibold">Import history</h2>
                </div>
                <DataTable
                    columns={[
                        { field: 'reference', label: 'Reference', width: '9rem' },
                        { field: 'source_name', label: 'Workbook' },
                        { field: 'status', label: 'Status', width: '9rem', render: (row) => <StatusBadge status={row.status} /> },
                        { field: 'rows_total', label: 'Rows', width: '5rem' },
                        { field: 'controls_added', label: 'Added', width: '6rem' },
                        { field: 'controls_changed', label: 'Changed', width: '6rem' },
                        { field: 'created_by', label: 'Run by', width: '12rem' },
                        { field: 'created_at', label: 'When', width: '12rem', render: (row) => formatDateTime(row.created_at) },
                    ]}
                    data={imports}
                    emptyMessage="No workbook has been imported yet."
                    onRowClick={(row) => {
                        show(null);
                        router.get(route('racm.import.index'), { pending: row.id }, { preserveState: true });
                    }}
                />
            </div>

            {describing && (
                <Modal show maxWidth="lg" title={describing.sheet} onClose={() => setDescribing(null)}>
                    <form onSubmit={saveTab} className="space-y-4">
                        <div>
                            <InputLabel htmlFor="tab-auditor" value="Auditor" />
                            <TextInput
                                id="tab-auditor"
                                value={describing.auditor}
                                onChange={(e) => setDescribing({ ...describing, auditor: e.target.value })}
                            />
                            <InputError message={errors?.auditor} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="tab-sent" value="Date sent" />
                            <TextInput
                                id="tab-sent"
                                type="date"
                                max={new Date().toISOString().slice(0, 10)}
                                value={describing.sent_on}
                                onChange={(e) => setDescribing({ ...describing, sent_on: e.target.value })}
                            />
                            <InputError message={errors?.sent_on} className="mt-1" />
                        </div>
                        <InputError message={errors?.sheet} />
                        <div className="flex justify-end gap-2">
                            <SecondaryButton type="button" disabled={busy} onClick={() => setDescribing(null)}>
                                Cancel
                            </SecondaryButton>
                            <PrimaryButton disabled={busy}>Save</PrimaryButton>
                        </div>
                    </form>
                </Modal>
            )}

            <Modal show={scoping !== null} maxWidth="lg" title={scoping?.fsli} onClose={() => setScoping(null)}>
                <p className="text-sm text-[var(--color-text-secondary)]">
                    New controls on this account cover the entities ticked here. A control also used on another account covers that
                    account&rsquo;s entities too.
                </p>
                <div className="mt-3 space-y-2">
                    {choices.map((entity) => (
                        <label key={entity.id} className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={scoping?.ids.includes(entity.id) ?? false}
                                onChange={(e) =>
                                    setScoping({
                                        ...scoping,
                                        ids: e.target.checked
                                            ? [...scoping.ids, entity.id]
                                            : scoping.ids.filter((id) => id !== entity.id),
                                    })
                                }
                            />
                            {entity.legal_name}
                        </label>
                    ))}
                </div>
                <InputError message={errors?.entity_ids ?? errors?.account} className="mt-2" />
                <div className="mt-5 flex justify-end gap-2">
                    <SecondaryButton type="button" disabled={busy} onClick={() => setScoping(null)}>
                        Cancel
                    </SecondaryButton>
                    <PrimaryButton type="button" disabled={busy || !scoping?.ids.length} onClick={saveScope}>
                        Save
                    </PrimaryButton>
                </div>
            </Modal>

            <ConfirmDialog
                show={confirming === 'commit'}
                variant="primary"
                title="Commit this import?"
                message={
                    pending &&
                    `${pending.controls_added} control(s) and ${pending.risks_added} risk(s) will be created and ${pending.controls_changed} control(s) amended. New controls are drafts and nobody is emailed.` +
                        (limited > 0 ? ` ${limited} account(s) are limited to some of the entities.` : '') +
                        (defaults > 0 ? ` ${defaults} conflict(s) will use the default.` : '')
                }
                confirmLabel="Commit the import"
                processing={busy}
                onConfirm={() => router.post(route('racm.import.commit', pending.id), {}, options)}
                onCancel={() => setConfirming(null)}
            />
            <ConfirmDialog
                show={confirming === 'discard'}
                title="Discard this import?"
                message="Nothing has been written to the library. The staged rows stay in the history."
                confirmLabel="Discard"
                processing={busy}
                onConfirm={() => router.delete(route('racm.import.discard', pending.id), options)}
                onCancel={() => setConfirming(null)}
            />
        </AuthenticatedLayout>
    );
}

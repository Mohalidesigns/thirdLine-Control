import Checkbox from '@/Components/Checkbox';
import ConfirmDialog from '@/Components/ConfirmDialog';
import DataTable from '@/Components/DataTable';
import EmptyState from '@/Components/EmptyState';
import FilterBar from '@/Components/FilterBar';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PageHeader from '@/Components/PageHeader';
import Pagination from '@/Components/Pagination';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import StatCard from '@/Components/StatCard';
import StatusBadge from '@/Components/StatusBadge';
import TabBar from '@/Components/TabBar';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, Download, Pencil, Plus, Trash2, Upload } from 'lucide-react';
import { Fragment, useEffect, useState } from 'react';

const SHORT = {
    completeness: 'C',
    accuracy: 'A',
    classification: 'CL',
    existence_occurrence: 'E/O',
    rights_obligations: 'R/O',
    valuation_allocation: 'V/A',
    presentation_disclosure: 'P/D',
};

function Detail({ label, children }) {
    return (
        <div>
            <dt className="text-xs font-medium text-gray-500">{label}</dt>
            <dd className="mt-0.5 whitespace-pre-line text-sm">{children || '—'}</dd>
        </div>
    );
}

/** CR-05 phase 3: the matrix, its assertion coverage, and its export. */
export default function Index({
    lines = { data: [], links: [] },
    filters = {},
    coverage = [],
    summary = {},
    assertions = {},
    gaps = {},
    statuses = [],
    accounts = [],
    entities = [],
    can = {},
}) {
    const [tab, setTab] = useState('matrix');
    const [open, setOpen] = useState(null);
    const [editing, setEditing] = useState(null);
    const [removing, setRemoving] = useState(null);
    const [busy, setBusy] = useState(false);

    // Laravel sends an empty filter set as [].
    const current = Array.isArray(filters) ? {} : filters;
    const columns = Object.entries(assertions);

    const showCell = (account, assertion) => {
        if (!account.id) return;
        setTab('matrix');
        router.get(route('racm.index'), { account: account.id, ...(assertion ? { assertion } : {}) }, { preserveState: true });
    };

    return (
        <AuthenticatedLayout header="Risk & Control Matrix">
            <Head title="Risk & Control Matrix" />

            <PageHeader
                title="Risk and control matrix"
                subtitle="Financial reporting risks, the controls that answer them, and the assertions they cover"
                actions={
                    <>
                        {can.export && lines.total > 0 && (
                            <a href={route('racm.export', current)} className="btn-secondary">
                                <Download className="me-1.5 h-4 w-4" aria-hidden="true" />
                                Export to Excel
                            </a>
                        )}
                        {can.import && (
                            <Link href={route('racm.import.index')} className="btn-secondary">
                                <Upload className="me-1.5 h-4 w-4" aria-hidden="true" />
                                Import workbook
                            </Link>
                        )}
                        {can.add && (
                            <PrimaryButton type="button" onClick={() => setEditing({})}>
                                <Plus className="me-1.5 h-4 w-4" aria-hidden="true" />
                                Add row
                            </PrimaryButton>
                        )}
                    </>
                }
            />

            <div className="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatCard title="Matrix rows" value={summary.lines ?? 0} subtitle={`${summary.accounts ?? 0} account(s)`} tone="blue" />
                <StatCard
                    title="Controls"
                    value={summary.controls ?? 0}
                    subtitle={`${summary.active_controls ?? 0} active`}
                    tone="blue"
                />
                <StatCard
                    title="Risks"
                    value={summary.risks ?? 0}
                    subtitle={`${summary.unassessed_risks ?? 0} not assessed`}
                    tone={summary.unassessed_risks > 0 ? 'amber' : 'blue'}
                />
                <StatCard
                    title="No test frequency"
                    value={summary.no_test_plan ?? 0}
                    subtitle="Control(s) nobody is due to test"
                    tone={summary.no_test_plan > 0 ? 'amber' : 'emerald'}
                    href={route('racm.index', { gap: 'no_test_plan' })}
                />
            </div>

            <TabBar
                tabs={[
                    { name: 'matrix', label: 'Matrix', count: lines.total },
                    { name: 'coverage', label: 'Assertion coverage', count: coverage.length },
                ]}
                active={tab}
                onChange={setTab}
            />

            {tab === 'matrix' && (
                <>
                    <FilterBar
                        route="racm.index"
                        currentFilters={current}
                        searchPlaceholder="Process, risk or control"
                        filters={[
                            { name: 'search', type: 'search', label: 'Search' },
                            { name: 'account', type: 'select', label: 'Account', options: accounts.map((a) => ({ value: a.id, label: a.name })) },
                            { name: 'assertion', type: 'select', label: 'Assertion', options: columns.map(([value, label]) => ({ value, label })) },
                            { name: 'entity', type: 'select', label: 'Legal entity', options: entities.map((e) => ({ value: e.id, label: e.legal_name })) },
                            { name: 'status', type: 'select', label: 'Control status', options: statuses },
                            { name: 'gap', type: 'select', label: 'Needs attention', options: Object.entries(gaps).map(([value, label]) => ({ value, label })) },
                        ]}
                    />

                    <div className="card">
                        {lines.data.length === 0 ? (
                            <EmptyState
                                title={Object.keys(current).length > 0 ? 'No row matches these filters.' : 'The matrix is empty. Import the workbook or add a row.'}
                            />
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="data-table">
                                    <thead>
                                        <tr>
                                            <th style={{ width: '8rem' }}>Process</th>
                                            <th>Risk</th>
                                            {columns.map(([key, label]) => (
                                                <th key={key} title={label} className="!px-1 !text-center">
                                                    <abbr title={label} className="no-underline">{SHORT[key]}</abbr>
                                                </th>
                                            ))}
                                            <th>Control</th>
                                            <th style={{ width: '8rem' }}>Runs / tested</th>
                                            <th style={{ width: '8rem' }}>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {lines.data.map((line) => (
                                            <Fragment key={line.id}>
                                                <tr>
                                                    <td>
                                                        <button
                                                            type="button"
                                                            className="text-start"
                                                            aria-expanded={open === line.id}
                                                            onClick={() => setOpen(open === line.id ? null : line.id)}
                                                        >
                                                            <span className="block font-mono text-sm text-[var(--color-primary)] hover:underline">
                                                                {line.process_ref ?? 'Details'}
                                                            </span>
                                                            <span className="block text-xs text-gray-500">{line.account ?? 'No account'}</span>
                                                        </button>
                                                    </td>
                                                    <td>
                                                        {line.risk?.title ?? '—'}
                                                        {line.risk?.deleted && <span className="badge ms-1 bg-red-100 text-red-700">Deleted</span>}
                                                    </td>
                                                    {columns.map(([key, label]) => (
                                                        <td key={key} className="!px-1 text-center">
                                                            {line.assertions.includes(key) && (
                                                                <Check className="mx-auto h-4 w-4 text-green-600" aria-label={label} />
                                                            )}
                                                        </td>
                                                    ))}
                                                    <td>
                                                        <span className="block font-mono text-xs text-gray-500">
                                                            {[line.control_number, line.control?.control_ref].filter(Boolean).join(' · ')}
                                                        </span>
                                                        {line.control?.viewable ? (
                                                            <Link href={route('controls.show', line.control.id)} className="hover:underline">
                                                                {line.control.title}
                                                            </Link>
                                                        ) : (
                                                            (line.control?.title ?? '—')
                                                        )}
                                                    </td>
                                                    <td className="text-sm">
                                                        {line.control?.frequency ?? '—'}
                                                        <span className={`block text-xs ${line.control?.planned ? 'text-gray-500' : 'text-amber-700'}`}>
                                                            {line.control?.planned
                                                                ? `Tested ${line.control.test_frequency ?? 'as it runs'}`
                                                                : 'No test frequency'}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <StatusBadge status={line.control?.deleted ? 'Deleted' : line.control?.status} />
                                                    </td>
                                                </tr>
                                                {open === line.id && (
                                                    <tr>
                                                        <td colSpan={columns.length + 5} className="bg-gray-50">
                                                            <dl className="grid grid-cols-1 gap-4 py-2 sm:grid-cols-2 lg:grid-cols-4">
                                                                <Detail label="Process name">{line.process_name}</Detail>
                                                                <Detail label="Owner">{line.control?.owner}</Detail>
                                                                <Detail label="Legal entities">{line.control?.entities.join(', ')}</Detail>
                                                                <Detail label="IT dependencies">{line.control?.applications.join(', ')}</Detail>
                                                                <Detail label="Risk description">{line.risk?.description}</Detail>
                                                                <Detail label="Risk rating">
                                                                    {line.risk?.assessed ? line.risk.band : 'Not assessed'}
                                                                    {can.risks && line.risk && !line.risk.deleted && (
                                                                        <Link
                                                                            href={route('risks.show', line.risk.id)}
                                                                            className="ms-2 text-[var(--color-primary)] hover:underline"
                                                                        >
                                                                            {line.risk.code}
                                                                        </Link>
                                                                    )}
                                                                </Detail>
                                                                <Detail label="Control objective">{line.control?.objective}</Detail>
                                                                <Detail label="Control description">{line.control?.description}</Detail>
                                                                <Detail label="Type and method">
                                                                    {[line.control?.type, line.control?.nature, line.control?.is_key_control && 'Key'].filter(Boolean).join(' · ')}
                                                                </Detail>
                                                                <Detail label="Fraud control">
                                                                    {line.control?.is_fraud_control == null ? null : line.control.is_fraud_control ? 'Yes' : 'No'}
                                                                </Detail>
                                                                <Detail label="Key spreadsheet">{line.control?.key_spreadsheet}</Detail>
                                                                <Detail label="Design / operating">
                                                                    {line.control && `${line.control.design_effectiveness} / ${line.control.operating_effectiveness}`}
                                                                </Detail>
                                                            </dl>
                                                            {can.manage && (
                                                                <div className="flex gap-2 pb-2">
                                                                    <SecondaryButton type="button" onClick={() => setEditing(line)}>
                                                                        <Pencil className="me-1.5 h-4 w-4" aria-hidden="true" />
                                                                        Edit row
                                                                    </SecondaryButton>
                                                                    <SecondaryButton type="button" onClick={() => setRemoving(line)}>
                                                                        <Trash2 className="me-1.5 h-4 w-4" aria-hidden="true" />
                                                                        Remove from matrix
                                                                    </SecondaryButton>
                                                                </div>
                                                            )}
                                                        </td>
                                                    </tr>
                                                )}
                                            </Fragment>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <Pagination paginator={lines} />
                    </div>
                </>
            )}

            {tab === 'coverage' && (
                <>
                    <p className="mb-3 text-sm text-[var(--color-text-secondary)]">
                        Matrix rows answering each assertion, and in brackets how many rest on an active control. An empty cell may be
                        right for that account. Select a number to see its rows.
                    </p>
                    <div className="card">
                        <DataTable
                            columns={[
                                {
                                    field: 'account',
                                    label: 'Account',
                                    render: (row) =>
                                        row.id ? (
                                            <button type="button" className="text-start hover:underline" onClick={() => showCell(row)}>
                                                {row.account}
                                            </button>
                                        ) : (
                                            row.account
                                        ),
                                },
                                { field: 'rows', label: 'Rows', width: '5rem' },
                                ...columns.map(([key, label]) => ({
                                    field: key,
                                    label,
                                    render: (row) => {
                                        const cell = row.assertions[key];

                                        return cell.rows === 0 ? (
                                            <span className="text-amber-700">None</span>
                                        ) : (
                                            <button
                                                type="button"
                                                disabled={!row.id}
                                                className="tabular-nums enabled:hover:underline"
                                                onClick={() => showCell(row, key)}
                                            >
                                                {cell.rows} <span className="text-gray-500">({cell.active})</span>
                                            </button>
                                        );
                                    },
                                })),
                            ]}
                            data={coverage}
                            emptyMessage="The matrix is empty."
                        />
                    </div>
                </>
            )}

            {editing && (
                <LineForm line={editing} assertions={columns} accounts={accounts} onClose={() => setEditing(null)} />
            )}

            <ConfirmDialog
                show={removing !== null}
                title="Remove this row from the matrix?"
                message={
                    removing &&
                    `${removing.process_ref ?? 'The row'} leaves the matrix. Its risk and control stay in their registers and stay mapped to each other. If the next workbook still has it, the import asks whether to put it back.`
                }
                confirmLabel="Remove"
                processing={busy}
                onCancel={() => setRemoving(null)}
                onConfirm={() =>
                    router.delete(route('racm.lines.destroy', removing.id), {
                        preserveScroll: true,
                        onStart: () => setBusy(true),
                        onFinish: () => {
                            setBusy(false);
                            setRemoving(null);
                        },
                    })
                }
            />
        </AuthenticatedLayout>
    );
}

function LineForm({ line, assertions, accounts, onClose }) {
    const creating = !line.id;
    const form = useForm({
        risk_id: null,
        control_id: null,
        account: line.account ?? '',
        assertions: line.assertions ?? [],
        process_ref: line.process_ref ?? '',
        process_name: line.process_name ?? '',
        control_number: line.control_number ?? '',
    });
    const { data, setData, errors, processing } = form;

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: true, onSuccess: onClose };

        if (creating) {
            form.post(route('racm.lines.store'), options);
        } else {
            form.transform(({ risk_id, control_id, ...rest }) => rest);
            form.put(route('racm.lines.update', line.id), options);
        }
    };

    return (
        <Modal show title={creating ? 'Add a matrix row' : `Edit ${line.process_ref ?? 'matrix row'}`} onClose={onClose}>
            <form onSubmit={submit} className="space-y-4">
                {creating ? (
                    <>
                        <Picker kind="risk" label="Risk" onChange={(id) => setData('risk_id', id)} error={errors.risk_id} />
                        <Picker kind="control" label="Control" onChange={(id) => setData('control_id', id)} error={errors.control_id} />
                    </>
                ) : (
                    <p className="text-sm text-[var(--color-text-secondary)]">
                        {line.risk?.title} · {line.control?.title}
                    </p>
                )}

                <div>
                    <InputLabel htmlFor="account" value="Account (FSLI)" />
                    <TextInput id="account" list="racm-accounts" value={data.account} onChange={(e) => setData('account', e.target.value)} />
                    <datalist id="racm-accounts">
                        {accounts.map((a) => (
                            <option key={a.id} value={a.name} />
                        ))}
                    </datalist>
                    <InputError message={errors.account} className="mt-1" />
                </div>

                <fieldset>
                    <legend className="form-label">Assertions</legend>
                    <div className="mt-1 grid grid-cols-1 gap-2 sm:grid-cols-2">
                        {assertions.map(([key, label]) => (
                            <label key={key} className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={data.assertions.includes(key)}
                                    onChange={(e) =>
                                        setData('assertions', e.target.checked ? [...data.assertions, key] : data.assertions.filter((a) => a !== key))
                                    }
                                />
                                {label}
                            </label>
                        ))}
                    </div>
                    <InputError message={errors.assertions} className="mt-1" />
                </fieldset>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <InputLabel htmlFor="process_ref" value="Process number" />
                        <TextInput
                            id="process_ref"
                            value={data.process_ref}
                            disabled={!!line.process_ref}
                            onChange={(e) => setData('process_ref', e.target.value)}
                        />
                        <InputError message={errors.process_ref} className="mt-1" />
                    </div>
                    <div>
                        <InputLabel htmlFor="process_name" value="Process name" />
                        <TextInput id="process_name" value={data.process_name} onChange={(e) => setData('process_name', e.target.value)} />
                        <InputError message={errors.process_name} className="mt-1" />
                    </div>
                    <div>
                        <InputLabel htmlFor="control_number" value="Control #" />
                        <TextInput id="control_number" value={data.control_number} onChange={(e) => setData('control_number', e.target.value)} />
                        <InputError message={errors.control_number} className="mt-1" />
                    </div>
                </div>

                <InputError message={errors.racm_line} />

                <div className="flex justify-end gap-2">
                    <SecondaryButton type="button" onClick={onClose}>
                        Cancel
                    </SecondaryButton>
                    <PrimaryButton disabled={processing || (creating && (!data.risk_id || !data.control_id))}>
                        {creating ? 'Add row' : 'Save row'}
                    </PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

/** Search-as-you-type over the register; hundreds of records rule out a select. */
function Picker({ kind, label, onChange, error }) {
    const [text, setText] = useState('');
    const [chosen, setChosen] = useState(null);
    const [found, setFound] = useState([]);

    useEffect(() => {
        if (chosen) return undefined;

        let live = true;
        const timer = setTimeout(() => {
            fetch(route('racm.options', { kind, q: text }), { headers: { Accept: 'application/json' } })
                .then((response) => (response.ok ? response.json() : []))
                .then((json) => live && setFound(json));
        }, 250);

        return () => {
            live = false;
            clearTimeout(timer);
        };
    }, [kind, text, chosen]);

    const choose = (record) => {
        setChosen(record);
        onChange(record?.id ?? null);
    };

    return (
        <div>
            <InputLabel htmlFor={`pick-${kind}`} value={label} required />
            {chosen ? (
                <div className="mt-1 flex items-start justify-between gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm">
                    <span>
                        <span className="font-mono text-xs text-gray-500">{chosen.ref}</span> {chosen.title}
                    </span>
                    <button type="button" className="text-[var(--color-primary)] hover:underline" onClick={() => choose(null)}>
                        Change
                    </button>
                </div>
            ) : (
                <>
                    <TextInput
                        id={`pick-${kind}`}
                        value={text}
                        placeholder={`Search ${kind}s by reference or title`}
                        autoComplete="off"
                        onChange={(e) => setText(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                    />
                    <ul className="mt-1 max-h-36 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                        {found.length === 0 && <li className="px-3 py-2 text-sm text-gray-500">Nothing found.</li>}
                        {found.map((record) => (
                            <li key={record.id}>
                                <button type="button" className="w-full px-3 py-1.5 text-start text-sm hover:bg-gray-50" onClick={() => choose(record)}>
                                    <span className="font-mono text-xs text-gray-500">{record.ref}</span> {record.title}
                                </button>
                            </li>
                        ))}
                    </ul>
                </>
            )}
            <InputError message={error} className="mt-1" />
        </div>
    );
}

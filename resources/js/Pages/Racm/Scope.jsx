import DataTable from '@/Components/DataTable';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PageHeader from '@/Components/PageHeader';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import StatCard from '@/Components/StatCard';
import TextArea from '@/Components/TextArea';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate } from '@/utils';
import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';

function Decision({ value }) {
    if (value === null) return <span className="badge bg-yellow-100 text-yellow-800">Not decided</span>;

    return value ? <span className="badge bg-blue-100 text-blue-700">Significant</span> : <span className="badge bg-gray-100 text-gray-700">Not significant</span>;
}

/** CR-05 phase 4: the accounts the FRC ICFR report is scoped by. */
export default function Scope({ accounts = [], summary = {}, can = {} }) {
    const [deciding, setDeciding] = useState(null);

    return (
        <AuthenticatedLayout header="ICFR Scope">
            <Head title="ICFR scope" />

            <PageHeader
                title="ICFR scope"
                subtitle="Which accounts are significant to the financial statements, and why. The FRC ICFR report takes its scope from here."
            />

            <div className="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatCard title="Significant accounts" value={summary.significant ?? 0} subtitle={`${summary.processes ?? 0} process(es) in scope`} tone="blue" />
                <StatCard
                    title="Not decided"
                    value={summary.undecided ?? 0}
                    subtitle="The report cannot be filed until each is"
                    tone={summary.undecided > 0 ? 'amber' : 'emerald'}
                />
                <StatCard
                    title="Key controls in scope"
                    value={summary.key_controls ?? 0}
                    subtitle={`${summary.key_not_active ?? 0} more not yet approved`}
                    tone={summary.key_not_active > 0 ? 'amber' : 'blue'}
                />
                <StatCard
                    title="Rows with no account"
                    value={summary.rows_without_account ?? 0}
                    subtitle="Outside the population"
                    tone={summary.rows_without_account > 0 ? 'amber' : 'emerald'}
                />
            </div>

            <div className="card">
                <DataTable
                    columns={[
                        { field: 'name', label: 'Account' },
                        {
                            field: 'is_significant',
                            label: 'Decision',
                            width: '16rem',
                            render: (row) => (
                                <>
                                    <Decision value={row.is_significant} />
                                    {row.basis && <span className="mt-1 block whitespace-pre-line text-xs">{row.basis}</span>}
                                    {row.decided_at && (
                                        <span className="mt-1 block text-xs text-gray-500">
                                            {row.decided_by ?? 'Former user'}, {formatDate(row.decided_at)}
                                        </span>
                                    )}
                                </>
                            ),
                        },
                        { field: 'rows', label: 'Rows', width: '4rem' },
                        {
                            field: 'key_controls',
                            label: 'Key controls',
                            width: '8rem',
                            render: (row) => `${row.key_controls_active} active of ${row.key_controls}`,
                        },
                        { field: 'assertions', label: 'Assertions', render: (row) => row.assertions.join(', ') || 'None' },
                        ...(can.decide
                            ? [
                                  {
                                      field: 'id',
                                      label: '',
                                      width: '6rem',
                                      render: (row) => (
                                          <button type="button" className="text-[var(--color-primary)] hover:underline" onClick={() => setDeciding(row)}>
                                              {row.is_significant === null ? 'Decide' : 'Change'}
                                          </button>
                                      ),
                                  },
                              ]
                            : []),
                    ]}
                    data={accounts}
                    emptyMessage="The matrix has no accounts yet. Without one, the ICFR report asks the officer for its scope."
                />
            </div>

            {deciding && <DecisionForm account={deciding} onClose={() => setDeciding(null)} />}
        </AuthenticatedLayout>
    );
}

function DecisionForm({ account, onClose }) {
    const form = useForm({ is_significant: account.is_significant, materiality_basis: account.basis ?? '' });
    const { data, setData, errors, processing } = form;

    return (
        <Modal show title={account.name} onClose={onClose}>
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put(route('icfr.scope.update', account.id), { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <fieldset>
                    <legend className="form-label">Is this account significant to the financial statements?</legend>
                    <div className="mt-1 flex gap-6">
                        {[
                            [true, 'Significant'],
                            [false, 'Not significant'],
                        ].map(([value, label]) => (
                            <label key={label} className="flex items-center gap-2 text-sm">
                                <input type="radio" name="is_significant" checked={data.is_significant === value} onChange={() => setData('is_significant', value)} />
                                {label}
                            </label>
                        ))}
                    </div>
                    <InputError message={errors.is_significant} className="mt-1" />
                </fieldset>
                <div>
                    <InputLabel htmlFor="basis" value="Why" required />
                    <TextArea id="basis" value={data.materiality_basis} onChange={(e) => setData('materiality_basis', e.target.value)} />
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">The report shows this with your name and today&rsquo;s date.</p>
                    <InputError message={errors.materiality_basis} className="mt-1" />
                </div>
                <div className="flex justify-end gap-2">
                    <SecondaryButton type="button" onClick={onClose}>
                        Cancel
                    </SecondaryButton>
                    <PrimaryButton disabled={processing || data.is_significant === null}>Record decision</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}

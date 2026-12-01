import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import RichTextEditor from '@/Components/RichTextEditor';
import SelectInput from '@/Components/SelectInput';
import TextArea from '@/Components/TextArea';
import TextInput from '@/Components/TextInput';
import { X } from 'lucide-react';
import { useState } from 'react';

/**
 * Shared control form used by Create and Edit, structured per the
 * thirdLine reference: Control Details → Classification →
 * Assessment Schedule → Ownership.
 */
export default function ControlForm({
    form,
    onSubmit,
    submitLabel = 'Save control',
    controlRef = null,
    categories = [],
    processes = [],
    units = [],
    users = [],
    types = [],
    natures = [],
    frequencies = [],
    cosoComponents = [],
    functionGroupings = [],
    controlLevels = [],
    keySpreadsheetOptions = [],
    itApplications = [],
    legalEntities = [],
    requireChangeReason = false,
}) {
    const { data, setData, processing, errors } = form;

    return (
        <form onSubmit={onSubmit} className="mx-auto max-w-4xl space-y-6">
            <div className="card">
                <div className="card-header">
                    <h3 className="text-sm font-semibold">Control Details</h3>
                </div>
                <div className="card-body space-y-4">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel htmlFor="control_ref" value="Control Reference" />
                            <TextInput id="control_ref" value={controlRef ?? ''} disabled className="bg-gray-50 font-mono" />
                            <p className="mt-1 text-xs text-gray-400">Assigned automatically.</p>
                        </div>
                        <div>
                            <InputLabel htmlFor="title" value="Title" required />
                            <TextInput
                                id="title"
                                value={data.title}
                                onChange={(e) => setData('title', e.target.value)}
                                placeholder="e.g., Segregation of Duties - Treasury"
                            />
                            <InputError message={errors.title} className="mt-1" />
                        </div>
                    </div>

                    <div>
                        <InputLabel htmlFor="description" value="Description" />
                        <RichTextEditor
                            id="description"
                            value={data.description_rich ?? data.description}
                            onChange={(doc, plain) => setData((d) => ({ ...d, description: plain, description_rich: doc }))}
                            placeholder="Describe the control objective, what it does, and how it mitigates risk…"
                            tools="default"
                            minHeight={140}
                        />
                        <InputError message={errors.description} className="mt-1" />
                    </div>

                    <div>
                        <InputLabel htmlFor="objective" value="Control objective" />
                        <RichTextEditor
                            id="objective"
                            value={data.objective_rich ?? data.objective}
                            onChange={(doc, plain) => setData((d) => ({ ...d, objective: plain, objective_rich: doc }))}
                            placeholder="What outcome must this control guarantee?"
                            tools="default"
                            minHeight={110}
                        />
                        <InputError message={errors.objective} className="mt-1" />
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel htmlFor="unit_id" value="Entity" />
                            <SelectInput id="unit_id" value={data.unit_id ?? ''} onChange={(e) => setData('unit_id', e.target.value || null)}>
                                <option value="">Select entity…</option>
                                {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                            </SelectInput>
                            <InputError message={errors.unit_id} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="department" value="Department" />
                            <TextInput
                                id="department"
                                value={data.department ?? ''}
                                onChange={(e) => setData('department', e.target.value)}
                                placeholder="e.g., Retail Banking"
                            />
                            <InputError message={errors.department} className="mt-1" />
                        </div>
                    </div>
                </div>
            </div>

            <div className="card">
                <div className="card-header">
                    <h3 className="text-sm font-semibold">Classification</h3>
                </div>
                <div className="card-body space-y-4">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <InputLabel htmlFor="type" value="Control Type" required />
                            <SelectInput id="type" value={data.type} onChange={(e) => setData('type', e.target.value)}>
                                {types.map((t) => <option key={t} value={t}>{t}</option>)}
                            </SelectInput>
                            <InputError message={errors.type} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="nature" value="Control Nature" required />
                            <SelectInput id="nature" value={data.nature} onChange={(e) => setData('nature', e.target.value)}>
                                {natures.map((n) => <option key={n} value={n}>{n}</option>)}
                            </SelectInput>
                            <InputError message={errors.nature} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="frequency" value="Frequency" required />
                            <SelectInput id="frequency" value={data.frequency} onChange={(e) => setData('frequency', e.target.value)}>
                                {frequencies.map((f) => <option key={f} value={f}>{f}</option>)}
                            </SelectInput>
                            <InputError message={errors.frequency} className="mt-1" />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <InputLabel htmlFor="library_level" value="Library Level" />
                            <SelectInput id="library_level" value={data.library_level ?? 'entity'} onChange={(e) => setData('library_level', e.target.value)}>
                                <option value="entity">Entity control</option>
                                <option value="group">Group control (master)</option>
                            </SelectInput>
                            <InputError message={errors.library_level} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="function_grouping" value="Function Grouping" />
                            <SelectInput id="function_grouping" value={data.function_grouping ?? ''} onChange={(e) => setData('function_grouping', e.target.value || null)}>
                                <option value="">Select function…</option>
                                {functionGroupings.map((g) => <option key={g} value={g}>{g}</option>)}
                            </SelectInput>
                            <InputError message={errors.function_grouping} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="control_level" value="Control Level" />
                            <SelectInput id="control_level" value={data.control_level ?? ''} onChange={(e) => setData('control_level', e.target.value || null)}>
                                <option value="">Select level…</option>
                                {controlLevels.map((l) => <option key={l} value={l}>{l}</option>)}
                            </SelectInput>
                            <InputError message={errors.control_level} className="mt-1" />
                        </div>
                    </div>

                    {data.library_level === 'group' && (
                        <label className="flex items-center gap-2">
                            <Checkbox
                                checked={!!data.is_distributable}
                                onChange={(e) => setData('is_distributable', e.target.checked)}
                            />
                            <span className="text-sm text-[var(--color-text-primary)]">
                                Distributable — entities receive their own instance of this control
                            </span>
                        </label>
                    )}

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel htmlFor="category_id" value="Control Category" />
                            <SelectInput id="category_id" value={data.category_id ?? ''} onChange={(e) => setData('category_id', e.target.value || null)}>
                                <option value="">Select category…</option>
                                {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                            </SelectInput>
                            <InputError message={errors.category_id} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="coso_component" value="COSO Component" />
                            <SelectInput id="coso_component" value={data.coso_component ?? ''} onChange={(e) => setData('coso_component', e.target.value || null)}>
                                <option value="">Select COSO component…</option>
                                {cosoComponents.map((c) => <option key={c} value={c}>{c}</option>)}
                            </SelectInput>
                            <InputError message={errors.coso_component} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="process_id" value="Business process" />
                            <SelectInput id="process_id" value={data.process_id ?? ''} onChange={(e) => setData('process_id', e.target.value || null)}>
                                <option value="">Select process…</option>
                                {processes.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                            </SelectInput>
                            <InputError message={errors.process_id} className="mt-1" />
                        </div>
                    </div>

                    <label className="flex items-center gap-2">
                        <Checkbox checked={!!data.is_key_control} onChange={(e) => setData('is_key_control', e.target.checked)} />
                        <span className="text-sm text-gray-600">Key control (primary reliance for a material risk)</span>
                    </label>
                </div>
            </div>

            <div className="card">
                <div className="card-header">
                    <h3 className="text-sm font-semibold">Financial Reporting (ICFR)</h3>
                </div>
                <div className="card-body space-y-4">
                    <label className="flex items-center gap-2">
                        <Checkbox checked={!!data.is_icfr} onChange={(e) => setData('is_icfr', e.target.checked)} />
                        <span className="text-sm text-[var(--color-text-primary)]">
                            Control over financial reporting — in scope for the risk and control matrix
                        </span>
                    </label>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel htmlFor="is_fraud_control" value="Fraud control" />
                            <SelectInput
                                id="is_fraud_control"
                                value={data.is_fraud_control === null || data.is_fraud_control === undefined ? '' : data.is_fraud_control ? '1' : '0'}
                                onChange={(e) => setData('is_fraud_control', e.target.value === '' ? null : e.target.value === '1')}
                            >
                                <option value="">Not answered</option>
                                <option value="1">Yes</option>
                                <option value="0">No</option>
                            </SelectInput>
                            <InputError message={errors.is_fraud_control} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="key_spreadsheet" value="Key spreadsheet" />
                            <SelectInput id="key_spreadsheet" value={data.key_spreadsheet ?? ''} onChange={(e) => setData('key_spreadsheet', e.target.value || null)}>
                                <option value="">Not answered</option>
                                {keySpreadsheetOptions.map((o) => <option key={o} value={o}>{o}</option>)}
                            </SelectInput>
                            <InputError message={errors.key_spreadsheet} className="mt-1" />
                        </div>
                    </div>
                    {legalEntities.length > 0 && (
                        <fieldset>
                            <legend className="form-label">Legal entities</legend>
                            <div className="mt-1 flex flex-wrap gap-x-6 gap-y-2">
                                {legalEntities.map((entity) => (
                                    <label key={entity.id} className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={(data.legal_entities ?? []).includes(entity.id)}
                                            onChange={(e) =>
                                                setData(
                                                    'legal_entities',
                                                    e.target.checked
                                                        ? [...(data.legal_entities ?? []), entity.id]
                                                        : (data.legal_entities ?? []).filter((id) => id !== entity.id),
                                                )
                                            }
                                        />
                                        {entity.legal_name}
                                    </label>
                                ))}
                            </div>
                            <InputError message={errors.legal_entities} className="mt-1" />
                        </fieldset>
                    )}
                    <ApplicationPicker
                        value={data.it_applications ?? []}
                        options={itApplications}
                        onChange={(names) => setData('it_applications', names)}
                        error={errors.it_applications}
                    />
                </div>
            </div>

            <div className="card">
                <div className="card-header">
                    <h3 className="text-sm font-semibold">Assessment Schedule</h3>
                </div>
                <div className="card-body">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel htmlFor="test_frequency" value="Test Frequency" required={!!data.is_icfr} />
                            <SelectInput id="test_frequency" value={data.test_frequency ?? ''} onChange={(e) => setData('test_frequency', e.target.value || null)}>
                                <option value="">Select test frequency…</option>
                                {frequencies.map((f) => <option key={f} value={f}>{f}</option>)}
                            </SelectInput>
                            <p className="mt-1 text-xs text-gray-400">
                                {data.is_icfr
                                    ? 'How often the control is tested, not how often it runs.'
                                    : 'Left blank, the control is tested as often as it runs.'}
                            </p>
                            <InputError message={errors.test_frequency} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel value="Status" />
                            <p className="mt-2 text-sm text-gray-500">
                                Managed by the approval workflow — new controls start as Draft and become Active once approved.
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <div className="card">
                <div className="card-header">
                    <h3 className="text-sm font-semibold">Ownership</h3>
                </div>
                <div className="card-body space-y-4">
                    <div>
                        <InputLabel htmlFor="owner_id" value="Control Owner" />
                        <SelectInput id="owner_id" value={data.owner_id ?? ''} onChange={(e) => setData('owner_id', e.target.value || null)}>
                            <option value="">Select owner…</option>
                            {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                        </SelectInput>
                        <InputError message={errors.owner_id} className="mt-1" />
                    </div>

                    <div>
                        <InputLabel htmlFor="owner_role" value="Owner role or team" />
                        <TextInput
                            id="owner_role"
                            value={data.owner_role ?? ''}
                            onChange={(e) => setData('owner_role', e.target.value)}
                            placeholder="e.g., Head, Financial Reporting"
                        />
                        <InputError message={errors.owner_role} className="mt-1" />
                    </div>

                    <div>
                        <InputLabel htmlFor="control_documentation" value="Control Documentation" />
                        <RichTextEditor
                            id="control_documentation"
                            value={data.control_documentation_rich ?? data.control_documentation}
                            onChange={(doc, plain) => setData((d) => ({ ...d, control_documentation: plain, control_documentation_rich: doc }))}
                            placeholder="Reference to policy documents, procedures, or standards that support this control…"
                            tools="default"
                            minHeight={110}
                        />
                        <InputError message={errors.control_documentation} className="mt-1" />
                    </div>

                    <div>
                        <InputLabel htmlFor="notes" value="Notes" />
                        <RichTextEditor
                            id="notes"
                            value={data.notes_rich ?? data.notes}
                            onChange={(doc, plain) => setData((d) => ({ ...d, notes: plain, notes_rich: doc }))}
                            placeholder="Any additional notes or context…"
                            tools="minimal"
                            minHeight={90}
                        />
                        <InputError message={errors.notes} className="mt-1" />
                    </div>
                </div>
            </div>

            {requireChangeReason && (
                <div className="card">
                    <div className="card-body">
                        <InputLabel htmlFor="change_reason" value="Reason for change" required />
                        <TextArea
                            id="change_reason"
                            value={data.change_reason ?? ''}
                            onChange={(e) => setData('change_reason', e.target.value)}
                            placeholder="Every amendment is versioned — record why this change is being made."
                        />
                        <InputError message={errors.change_reason} className="mt-1" />
                    </div>
                </div>
            )}

            <div className="flex justify-end gap-2">
                <SecondaryButton onClick={() => window.history.back()}>Cancel</SecondaryButton>
                <PrimaryButton disabled={processing}>{submitLabel}</PrimaryButton>
            </div>
        </form>
    );
}

/** Pick known applications or type a new one; Enter or comma adds it. */
function ApplicationPicker({ value, options, onChange, error }) {
    const [draft, setDraft] = useState('');

    const add = () => {
        const names = draft.split(',').map((n) => n.trim()).filter(Boolean);
        const seen = new Set(value.map((n) => n.toLowerCase()));
        const fresh = names.filter((n) => !seen.has(n.toLowerCase()) && seen.add(n.toLowerCase()));
        if (fresh.length) onChange([...value, ...fresh]);
        setDraft('');
    };

    return (
        <div>
            <InputLabel htmlFor="it_applications" value="IT applications" />
            <TextInput
                id="it_applications"
                list="it-application-options"
                value={draft}
                onChange={(e) => setDraft(e.target.value)}
                onBlur={add}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ',') {
                        e.preventDefault();
                        add();
                    }
                }}
                placeholder="Type a system name and press Enter"
            />
            <datalist id="it-application-options">
                {options.map((name) => <option key={name} value={name} />)}
            </datalist>
            {value.length > 0 && (
                <div className="mt-2 flex flex-wrap gap-1.5">
                    {value.map((name) => (
                        <span key={name} className="badge badge-status-draft">
                            {name}
                            <button
                                type="button"
                                className="ml-1"
                                aria-label={`Remove ${name}`}
                                onClick={() => onChange(value.filter((n) => n !== name))}
                            >
                                <X className="h-3 w-3" strokeWidth={2} />
                            </button>
                        </span>
                    ))}
                </div>
            )}
            <InputError message={error} className="mt-1" />
        </div>
    );
}

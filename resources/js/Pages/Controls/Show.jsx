import ActivityTab from '@/Components/ActivityTab';
import ConfirmDialog from '@/Components/ConfirmDialog';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PageHeader from '@/Components/PageHeader';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import SelectInput from '@/Components/SelectInput';
import SeverityBadge from '@/Components/SeverityBadge';
import RichTextViewer from '@/Components/RichTextViewer';
import StatCard from '@/Components/StatCard';
import StatusBadge from '@/Components/StatusBadge';
import TabBar from '@/Components/TabBar';
import TextArea from '@/Components/TextArea';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate, formatDateTime } from '@/utils';
import { toneFor } from '@/utils/tones';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Activity,
    BadgeCheck,
    BarChart3,
    ClipboardCheck,
    FlaskConical,
    History,
    LayoutDashboard,
    Play,
    ShieldAlert,
} from 'lucide-react';
import { useState } from 'react';

function Field({ label, children }) {
    return (
        <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{label}</p>
            <div className="mt-0.5 text-sm text-[var(--color-text-primary)]">{children ?? '—'}</div>
        </div>
    );
}

// Detail cards use the shared StatCard so the icon tile's tint always
// follows the value's semantic state, never a hardcoded colour.

const TABS = ['Overview', 'Linked Risks', 'Assessment History', 'Assess', 'Activity'];

export default function Show({
    control,
    recentTests = [],
    openExceptions = [],
    improvements = [],
    investigationFindings = [],
    ratings = [],
    assessments = [],
    designRatings = [],
    operatingRatings = [],
    stakeholderUnits = [],
    stakeholderUsers = [],
    stakeholderRoles = [],
    can = {},
}) {
    const [tab, setTab] = useState('Overview');
    const [showRetire, setShowRetire] = useState(false);
    const [showApprove, setShowApprove] = useState(false);
    const [showReject, setShowReject] = useState(false);
    const rejectForm = useForm({ reason: '' });

    const designForm = useForm({ design_result: '', notes: '' });
    const operatingForm = useForm({ operating_result: '', notes: '' });

    const submitDesign = (e) => {
        e.preventDefault();
        designForm.post(route('controls.assess', control.id), {
            preserveScroll: true,
            onSuccess: () => designForm.reset(),
        });
    };

    const submitOperating = (e) => {
        e.preventDefault();
        operatingForm.post(route('controls.assess', control.id), {
            preserveScroll: true,
            onSuccess: () => operatingForm.reset(),
        });
    };

    const tabMeta = (name) => ({
        Overview: { icon: LayoutDashboard },
        'Linked Risks': { icon: ShieldAlert, count: control.risks?.length ?? 0 },
        'Assessment History': { icon: History, count: assessments.length },
        Assess: { icon: ClipboardCheck },
        Activity: { icon: Activity },
    })[name] ?? {};

    const visibleTabs = TABS.filter((name) => name !== 'Assess' || can.assess);

    return (
        <AuthenticatedLayout header={control.control_ref}>
            <Head title={control.control_ref} />

            <PageHeader
                title={control.title}
                subtitle={<span className="font-mono">{control.control_ref} · v{control.current_version}</span>}
                breadcrumbs={[{ label: 'Control Library', href: route('controls.index') }, { label: control.title }]}
                actions={
                    <>
                        {can.update && control.status === 'Draft' && (
                            <PrimaryButton onClick={() => router.post(route('controls.submit', control.id))}>
                                Submit for approval
                            </PrimaryButton>
                        )}
                        {can.approve && (
                            <>
                                <PrimaryButton onClick={() => setShowApprove(true)}>Approve</PrimaryButton>
                                <SecondaryButton onClick={() => setShowReject(true)}>Return to draft</SecondaryButton>
                            </>
                        )}
                        {can.update && (
                            <Link href={route('controls.edit', control.id)} className="btn-secondary">
                                Edit
                            </Link>
                        )}
                        {can.retire && control.status === 'Active' && (
                            <SecondaryButton onClick={() => setShowRetire(true)}>Retire</SecondaryButton>
                        )}
                    </>
                }
            />

            {control.status === 'Draft' && control.return_reason && (
                <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    <p className="font-semibold">
                        Returned to draft by {control.returner?.name ?? 'the control function'}
                        {control.returned_at && ` · ${formatDateTime(control.returned_at)}`}
                    </p>
                    <p className="mt-1 whitespace-pre-line">{control.return_reason}</p>
                </div>
            )}

            <div className="mb-4 flex flex-wrap items-center gap-2">
                <StatusBadge status={control.status} />
                <StatusBadge status={control.type} />
                <StatusBadge status={control.design_effectiveness} />
                <StatusBadge status={control.operating_effectiveness} />
                {control.is_key_control && <span className="badge bg-[var(--color-accent)]/15 text-[#8a6d1a]">Key control</span>}
            </div>

            <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    title="Design Effectiveness"
                    value={control.design_effectiveness ?? '—'}
                    icon={BadgeCheck}
                    tone={toneFor(control.design_effectiveness)}
                />
                <StatCard
                    title="Operating Effectiveness"
                    value={control.operating_effectiveness ?? '—'}
                    icon={Play}
                    tone={toneFor(control.operating_effectiveness)}
                />
                <StatCard
                    title="Overall Score"
                    value={control.overall_rating ?? 'Not Rated'}
                    icon={BarChart3}
                    tone={toneFor(control.overall_rating)}
                />
                <StatCard
                    title="Test Status"
                    value={`${recentTests.length} Test${recentTests.length === 1 ? '' : 's'}`}
                    icon={FlaskConical}
                    tone={recentTests.length > 0 ? 'emerald' : 'slate'}
                    subtitle={control.last_assessed_at ? `Last: ${formatDate(control.last_assessed_at)}` : 'Not yet assessed'}
                />
            </div>

            <TabBar
                tabs={visibleTabs.map((name) => ({ name, ...tabMeta(name) }))}
                active={tab}
                onChange={setTab}
            />

            {tab === 'Overview' && (
                <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                    <div className="space-y-6 lg:col-span-2">
                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Control Information</h3></div>
                            <div className="card-body space-y-4">
                                {control.description && (
                                    <RichTextViewer value={control.description_rich} fallback={control.description} />
                                )}
                                {control.objective && (
                                    <Field label="Objective">
                                        <RichTextViewer value={control.objective_rich} fallback={control.objective} />
                                    </Field>
                                )}
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <Field label="Control Reference">
                                        <span className="font-mono">{control.control_ref}</span>
                                    </Field>
                                    <Field label="Entity">{control.unit?.name}</Field>
                                    <Field label="Department">{control.department}</Field>
                                    <Field label="Control Owner">{control.owner?.name}</Field>
                                </div>
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Classification</h3></div>
                            <div className="card-body space-y-4">
                                <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                                    <Field label="Control Type">{control.type}</Field>
                                    <Field label="Nature">{control.nature}</Field>
                                    <Field label="Frequency">{control.frequency}</Field>
                                    <Field label="Category">{control.category?.name}</Field>
                                    <Field label="COSO Component">{control.coso_component}</Field>
                                    <Field label="Test Frequency">{control.test_frequency}</Field>
                                    <Field label="Financial Reporting (ICFR)">{control.is_icfr ? 'In scope' : 'No'}</Field>
                                    <Field label="Fraud Control">
                                        {control.is_fraud_control === null ? null : control.is_fraud_control ? 'Yes' : 'No'}
                                    </Field>
                                    <Field label="Key Spreadsheet">{control.key_spreadsheet}</Field>
                                    <Field label="Owner Role">{control.owner_role}</Field>
                                    <Field label="Legal Entities">
                                        {control.legal_entities?.map((e) => e.legal_name).join(', ')}
                                    </Field>
                                    <Field label="IT Applications">
                                        {control.it_applications?.map((a) => a.name).join(', ')}
                                    </Field>
                                </div>
                                {control.framework_refs?.length > 0 && (
                                    <Field label="Framework references">
                                        <div className="flex flex-wrap gap-1.5">
                                            {control.framework_refs.map((ref) => (
                                                <span key={ref} className="badge badge-status-draft">{ref}</span>
                                            ))}
                                        </div>
                                    </Field>
                                )}
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Control Documentation</h3></div>
                            <div className="card-body">
                                {control.control_documentation
                                    ? <RichTextViewer value={control.control_documentation_rich} fallback={control.control_documentation} />
                                    : <span className="text-sm text-gray-400">No documentation referenced.</span>}
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Notes</h3></div>
                            <div className="card-body">
                                {control.notes
                                    ? <RichTextViewer value={control.notes_rich} fallback={control.notes} />
                                    : <span className="text-sm text-gray-400">No additional notes.</span>}
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header">
                                <h3 className="text-sm font-semibold">Recent tests</h3>
                                <Link href={route('test-scripts.create', { control_id: control.id })} className="text-sm text-[var(--color-primary)] hover:underline">
                                    Build test script
                                </Link>
                            </div>
                            <div className="card-body">
                                {recentTests.length ? (
                                    <ul className="divide-y divide-gray-100">
                                        {recentTests.map((test) => (
                                            <li key={test.id} className="flex items-center justify-between py-2 text-sm">
                                                <Link href={route('test-instances.show', test.id)} className="text-[var(--color-primary)] hover:underline">
                                                    <span className="font-mono text-xs">{test.reference}</span> · {test.period_label}
                                                </Link>
                                                <div className="flex items-center gap-2">
                                                    <span className="text-xs text-gray-500">{test.tester?.name ?? 'Unassigned'}</span>
                                                    <StatusBadge status={test.status} />
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-sm text-gray-400">No test instances yet.</p>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="space-y-6">
                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Effectiveness Summary</h3></div>
                            <div className="card-body space-y-3">
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-gray-600">Design</span>
                                    <StatusBadge status={control.design_effectiveness} />
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-gray-600">Operating</span>
                                    <StatusBadge status={control.operating_effectiveness} />
                                </div>
                                <div className="flex items-center justify-between border-t border-gray-100 pt-3 text-sm">
                                    <span className="font-medium text-[var(--color-text-primary)]">Overall</span>
                                    {control.overall_rating ? <StatusBadge status={control.overall_rating} /> : <span className="text-gray-400">—</span>}
                                </div>
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Quick Actions</h3></div>
                            <div className="card-body space-y-2">
                                {can.assess && (
                                    <button type="button" className="btn-primary w-full justify-center" onClick={() => setTab('Assess')}>
                                        Assess Control
                                    </button>
                                )}
                                {can.update && (
                                    <Link href={route('controls.edit', control.id)} className="btn-secondary w-full justify-center">
                                        Edit Control
                                    </Link>
                                )}
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Open exceptions</h3></div>
                            <div className="card-body">
                                {openExceptions.length ? (
                                    <ul className="space-y-2">
                                        {openExceptions.map((exception) => (
                                            <li key={exception.id} className="text-sm">
                                                <Link href={route('exceptions.show', exception.id)} className="flex items-center justify-between gap-2 hover:underline">
                                                    <span className="truncate text-[var(--color-primary)]">
                                                        <span className="font-mono text-xs">{exception.reference}</span> {exception.title}
                                                    </span>
                                                    <SeverityBadge severity={exception.severity} />
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-sm text-gray-400">None — nothing outstanding.</p>
                                )}
                            </div>
                        </div>

                        {can.viewStructure && (
                            <div className="card">
                                <div className="card-header"><h3 className="text-sm font-semibold">Control structure</h3></div>
                                <div className="card-body">
                                    {(control.control_entities ?? []).length ? (
                                        <ul className="space-y-2">
                                            {control.control_entities.map((entity) => (
                                                <li key={entity.id} className="text-sm">
                                                    <Link href={route('control-structure.entity', entity.id)} className="flex items-center justify-between gap-2 hover:underline">
                                                        <span className="truncate text-[var(--color-primary)]">{entity.name}</span>
                                                        <span className="flex shrink-0 items-center gap-1.5 text-xs text-gray-400">
                                                            {entity.control_unit?.code}
                                                            {entity.pivot?.is_key ? <span className="badge badge-status-active">Key</span> : null}
                                                        </span>
                                                    </Link>
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <p className="text-sm text-gray-400">Not attached to any control entity yet.</p>
                                    )}
                                </div>
                            </div>
                        )}

                        <StakeholderPanel
                            control={control}
                            units={stakeholderUnits}
                            users={stakeholderUsers}
                            roles={stakeholderRoles}
                            canManage={can.manageStakeholders}
                        />

                        {investigationFindings.length > 0 && (
                            <div className="card">
                                <div className="card-header">
                                    <h3 className="text-sm font-semibold">Implicated in investigations</h3>
                                </div>
                                <div className="card-body">
                                    <p className="mb-3 text-xs text-[var(--color-text-secondary)]">
                                        Findings of fact that name this control as having failed. A fraud investigation
                                        often implicates a control the testing programme never reached, which is why this
                                        panel is not the exception register.
                                    </p>
                                    <ul className="space-y-3">
                                        {investigationFindings.map((finding) => (
                                            <li key={finding.id} className="text-sm">
                                                <div className="flex items-center justify-between gap-2">
                                                    <Link
                                                        href={route('investigations.show', finding.investigation?.id)}
                                                        className="truncate font-mono text-xs text-[var(--color-primary)] hover:underline"
                                                    >
                                                        {finding.investigation?.reference}
                                                    </Link>
                                                    <SeverityBadge severity={finding.severity} />
                                                </div>
                                                <p className="mt-0.5 truncate text-[var(--color-text-primary)]">{finding.title}</p>
                                                <p className="mt-0.5 text-xs text-gray-400">
                                                    {finding.improvement_action
                                                        ? `Remediation ${finding.improvement_action.reference} — ${finding.improvement_action.status}`
                                                        : 'No remediation raised yet'}
                                                </p>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </div>
                        )}

                        {improvements.length > 0 && (
                            <div className="card">
                                <div className="card-header"><h3 className="text-sm font-semibold">Known improvements</h3></div>
                                <div className="card-body">
                                    <ul className="space-y-2">
                                        {improvements.map((improvement) => (
                                            <li key={improvement.id} className="flex items-center justify-between gap-2 text-sm">
                                                <span className="truncate">
                                                    <span className="font-mono text-xs text-[var(--color-primary)]">{improvement.reference}</span>{' '}
                                                    {improvement.title}
                                                </span>
                                                <StatusBadge status={improvement.status} />
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </div>
                        )}

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Version history</h3></div>
                            <div className="card-body">
                                <ol className="relative space-y-4 border-s border-gray-200 ps-4">
                                    {(control.versions ?? []).map((version) => (
                                        <li key={version.id} className="relative">
                                            <span className="absolute -start-[21px] top-1 h-2.5 w-2.5 rounded-full bg-[var(--color-accent)]" />
                                            <p className="text-sm font-medium text-[var(--color-text-primary)]">
                                                v{version.version_no}
                                                {version.version_no === control.current_version && (
                                                    <span className="ms-2 badge badge-status-active">Current</span>
                                                )}
                                            </p>
                                            <p className="text-xs text-gray-500">{version.change_reason}</p>
                                            <p className="text-xs text-gray-400">
                                                {version.author?.name ?? '—'} · {formatDate(version.effective_from)}
                                                {version.effective_to ? ` → ${formatDate(version.effective_to)}` : ''}
                                            </p>
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        </div>

                        <div className="card">
                            <div className="card-header"><h3 className="text-sm font-semibold">Metadata</h3></div>
                            <div className="card-body space-y-3">
                                <Field label="Created">{formatDate(control.created_at)}</Field>
                                <Field label="Last Updated">{formatDate(control.updated_at)}</Field>
                                {control.approved_at && (
                                    <Field label="Approved">
                                        {control.approver?.name} · {formatDateTime(control.approved_at)}
                                    </Field>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {tab === 'Linked Risks' && (
                <div className="card">
                    <div className="card-header"><h3 className="text-sm font-semibold">Linked Risks</h3></div>
                    {control.risks?.length ? (
                        <div className="overflow-x-auto">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Risk ID</th>
                                        <th>Risk Title</th>
                                        <th>Risk Category</th>
                                        <th>Inherent Rating</th>
                                        <th>Residual Rating</th>
                                        <th>Linked Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {control.risks.map((risk) => (
                                        <tr key={risk.id} className="cursor-pointer" onClick={() => router.visit(route('risks.show', risk.id))}>
                                            <td><span className="font-mono text-xs font-semibold text-[var(--color-primary)]">{risk.code}</span></td>
                                            <td className="font-medium text-[var(--color-text-primary)]">{risk.title}</td>
                                            <td>{risk.category ?? '—'}</td>
                                            <td><SeverityBadge severity={risk.inherent_rating} /></td>
                                            <td><SeverityBadge severity={risk.residual_rating} /></td>
                                            <td>{risk.pivot?.mapped_at ? formatDate(risk.pivot.mapped_at) : '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="card-body">
                            <p className="text-sm text-[var(--color-warning)]">Orphan control — no mapped risk.</p>
                        </div>
                    )}
                </div>
            )}

            {tab === 'Assessment History' && (
                <div className="card">
                    <div className="card-header">
                        <h3 className="text-sm font-semibold">Assessment History</h3>
                        {can.assess && (
                            <button type="button" className="btn-primary" onClick={() => setTab('Assess')}>
                                New Assessment
                            </button>
                        )}
                    </div>
                    {assessments.length ? (
                        <div className="overflow-x-auto">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Period</th>
                                        <th>Design Result</th>
                                        <th>Operating Result</th>
                                        <th>Assessed By</th>
                                        <th>Notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {assessments.map((assessment) => (
                                        <tr key={assessment.id}>
                                            <td>{formatDate(assessment.created_at)}</td>
                                            <td>{assessment.period_label}</td>
                                            <td>{assessment.design_result ? <StatusBadge status={assessment.design_result} /> : '—'}</td>
                                            <td>{assessment.operating_result ? <StatusBadge status={assessment.operating_result} /> : '—'}</td>
                                            <td>{assessment.assessor?.name ?? '—'}</td>
                                            <td className="max-w-xs truncate">{assessment.notes ?? '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="card-body">
                            <p className="text-sm text-gray-400">No assessments recorded yet.</p>
                        </div>
                    )}
                </div>
            )}

            {tab === 'Activity' && (
                <div className="card">
                    <div className="card-body">
                        <ActivityTab alias="control" entityId={control.id} />
                    </div>
                </div>
            )}

            {tab === 'Assess' && can.assess && (
                <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
                    <form onSubmit={submitDesign} className="card">
                        <div className="card-header flex-col items-start gap-1">
                            <h3 className="text-sm font-semibold">Design Effectiveness Assessment</h3>
                            <p className="text-xs font-normal text-gray-500">
                                Evaluate whether the control is appropriately designed to mitigate the identified risk
                            </p>
                        </div>
                        <div className="card-body space-y-4">
                            <div>
                                <InputLabel htmlFor="design_result" value="Design Effectiveness" required />
                                <SelectInput
                                    id="design_result"
                                    value={designForm.data.design_result}
                                    onChange={(e) => designForm.setData('design_result', e.target.value)}
                                >
                                    <option value="">— Select —</option>
                                    <option value="Adequate">Adequate - Control is properly designed</option>
                                    <option value="Inadequate">Inadequate - Control design has gaps</option>
                                </SelectInput>
                                <InputError message={designForm.errors.design_result} className="mt-1" />
                            </div>
                            <div>
                                <InputLabel htmlFor="design_notes" value="Assessment Notes" />
                                <TextArea
                                    id="design_notes"
                                    rows={4}
                                    value={designForm.data.notes}
                                    onChange={(e) => designForm.setData('notes', e.target.value)}
                                    placeholder="Document the rationale for your assessment, key observations, and any recommendations…"
                                />
                                <InputError message={designForm.errors.notes} className="mt-1" />
                            </div>
                            <div className="flex justify-end">
                                <PrimaryButton disabled={designForm.processing || !designForm.data.design_result}>
                                    Submit Design Assessment
                                </PrimaryButton>
                            </div>
                        </div>
                    </form>

                    <form onSubmit={submitOperating} className="card">
                        <div className="card-header flex-col items-start gap-1">
                            <h3 className="text-sm font-semibold">Operating Effectiveness Assessment</h3>
                            <p className="text-xs font-normal text-gray-500">
                                Evaluate whether the control is operating as designed over the assessment period
                            </p>
                        </div>
                        <div className="card-body space-y-4">
                            <div>
                                <InputLabel htmlFor="operating_result" value="Operating Effectiveness" required />
                                <SelectInput
                                    id="operating_result"
                                    value={operatingForm.data.operating_result}
                                    onChange={(e) => operatingForm.setData('operating_result', e.target.value)}
                                >
                                    <option value="">— Select —</option>
                                    <option value="Effective">Effective - Control is operating as designed</option>
                                    <option value="Partially Effective">Partially Effective - Some exceptions noted</option>
                                    <option value="Ineffective">Ineffective - Control is not operating as designed</option>
                                </SelectInput>
                                <InputError message={operatingForm.errors.operating_result} className="mt-1" />
                            </div>
                            <div>
                                <InputLabel htmlFor="operating_notes" value="Assessment Notes" />
                                <TextArea
                                    id="operating_notes"
                                    rows={4}
                                    value={operatingForm.data.notes}
                                    onChange={(e) => operatingForm.setData('notes', e.target.value)}
                                    placeholder="Document the testing performed, sample sizes, exceptions noted, and conclusions…"
                                />
                                <InputError message={operatingForm.errors.notes} className="mt-1" />
                            </div>
                            <div className="flex justify-end">
                                <PrimaryButton disabled={operatingForm.processing || !operatingForm.data.operating_result}>
                                    Submit Operating Assessment
                                </PrimaryButton>
                            </div>
                        </div>
                    </form>
                </div>
            )}

            <ConfirmDialog
                show={showApprove}
                title={`Approve ${control.control_ref}?`}
                message={`Version ${control.current_version} becomes the active control and testing starts against it.`}
                confirmLabel="Approve control"
                variant="primary"
                onConfirm={() => {
                    router.post(route('controls.approve', control.id));
                    setShowApprove(false);
                }}
                onCancel={() => setShowApprove(false)}
            />

            <ConfirmDialog
                show={showRetire}
                title={`Retire ${control.control_ref}?`}
                message="A retired control stops generating test instances. This transition cannot be reversed."
                confirmLabel="Retire control"
                onConfirm={() => {
                    router.post(route('controls.retire', control.id));
                    setShowRetire(false);
                }}
                onCancel={() => setShowRetire(false)}
            />

            <Modal show={showReject} maxWidth="md" onClose={() => setShowReject(false)} title="Return to draft">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        rejectForm.post(route('controls.reject', control.id), { onSuccess: () => setShowReject(false) });
                    }}
                    className="space-y-4"
                >
                    <TextArea
                        value={rejectForm.data.reason}
                        onChange={(e) => rejectForm.setData('reason', e.target.value)}
                        placeholder="Why is this control being returned?"
                    />
                    <div className="flex justify-end gap-2">
                        <SecondaryButton onClick={() => setShowReject(false)}>Cancel</SecondaryButton>
                        <PrimaryButton disabled={rejectForm.processing}>Return to draft</PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}

/**
 * CR2-A: cross-functional stakeholders. The owner row mirrors the
 * control's owning unit and is managed by reassigning the control; the
 * panel adds and removes co-owners, contributors and consulted units.
 */
function StakeholderPanel({ control, units, users, roles, canManage }) {
    const [adding, setAdding] = useState(false);
    const form = useForm({ organisation_unit_id: '', role: 'co_owner', user_id: '', notes: '' });

    const stakeholders = control.stakeholders ?? [];
    const takenUnitIds = stakeholders.map((s) => s.organisation_unit_id);

    const submit = (e) => {
        e.preventDefault();
        form.post(route('controls.stakeholders.store', control.id), {
            preserveScroll: true,
            onSuccess: () => { form.reset(); setAdding(false); },
        });
    };

    if (!canManage && stakeholders.length === 0) return null;

    return (
        <div className="card">
            <div className="card-header flex items-center justify-between">
                <h3 className="text-sm font-semibold">Stakeholders</h3>
                {canManage && (
                    <button type="button" className="text-xs font-medium text-[var(--color-primary)] hover:underline" onClick={() => setAdding(!adding)}>
                        {adding ? 'Close' : 'Add unit'}
                    </button>
                )}
            </div>
            <div className="card-body space-y-3">
                {stakeholders.length ? (
                    <ul className="space-y-2">
                        {stakeholders.map((stakeholder) => (
                            <li key={stakeholder.id} className="flex items-center justify-between gap-2 text-sm">
                                <span className="truncate">
                                    {stakeholder.organisation_unit?.name}
                                    {stakeholder.contact && (
                                        <span className="ml-1.5 text-xs text-gray-400">· {stakeholder.contact.name}</span>
                                    )}
                                </span>
                                <span className="flex shrink-0 items-center gap-2">
                                    <span className={`badge ${stakeholder.role === 'owner' ? 'badge-status-active' : 'badge-status-pending'}`}>
                                        {stakeholder.role.replaceAll('_', '-')}
                                    </span>
                                    {canManage && stakeholder.role !== 'owner' && (
                                        <button
                                            type="button"
                                            className="text-xs font-medium text-red-600 hover:underline"
                                            onClick={() => router.delete(route('controls.stakeholders.destroy', [control.id, stakeholder.id]), { preserveScroll: true })}
                                        >
                                            Remove
                                        </button>
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="text-sm text-gray-400">
                        No stakeholder units — this control's risk sits with its owning unit alone.
                    </p>
                )}

                {adding && (
                    <form onSubmit={submit} className="space-y-3 border-t border-gray-100 pt-3">
                        <div>
                            <InputLabel value="Unit" required />
                            <SelectInput value={form.data.organisation_unit_id} onChange={(e) => form.setData('organisation_unit_id', e.target.value)}>
                                <option value="">— select —</option>
                                {units.filter((u) => !takenUnitIds.includes(u.id)).map((u) => (
                                    <option key={u.id} value={u.id}>{u.name}</option>
                                ))}
                            </SelectInput>
                            <InputError message={form.errors.organisation_unit_id} />
                        </div>
                        <div>
                            <InputLabel value="Role" required />
                            <SelectInput value={form.data.role} onChange={(e) => form.setData('role', e.target.value)}>
                                {roles.map((r) => <option key={r} value={r}>{r.replaceAll('_', '-')}</option>)}
                            </SelectInput>
                            <InputError message={form.errors.role} />
                        </div>
                        <div>
                            <InputLabel value="Named contact (optional)" />
                            <SelectInput value={form.data.user_id} onChange={(e) => form.setData('user_id', e.target.value || '')}>
                                <option value="">— unit head —</option>
                                {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                            </SelectInput>
                        </div>
                        <div className="flex justify-end">
                            <PrimaryButton disabled={form.processing || !form.data.organisation_unit_id}>Add stakeholder</PrimaryButton>
                        </div>
                    </form>
                )}
            </div>
        </div>
    );
}

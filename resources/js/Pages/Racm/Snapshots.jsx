import DataTable from '@/Components/DataTable';
import PageHeader from '@/Components/PageHeader';
import Pagination from '@/Components/Pagination';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDate } from '@/utils';
import { Head, Link } from '@inertiajs/react';

/** CR-05 phase 4: every batch of the matrix an auditor was given. */
export default function Snapshots({ snapshots = { data: [], links: [] } }) {
    return (
        <AuthenticatedLayout header="Auditor Snapshots">
            <Head title="Auditor snapshots" />

            <PageHeader
                title="Auditor snapshots"
                subtitle="The matrix as each auditor received it. Nothing here can be changed or deleted."
                breadcrumbs={[{ label: 'Risk and control matrix', href: route('racm.index') }, { label: 'Auditor snapshots' }]}
            />

            <div className="card">
                <DataTable
                    columns={[
                        {
                            field: 'name',
                            label: 'Snapshot',
                            render: (row) => (
                                <Link href={route('racm.snapshots.show', row.id)} className="text-[var(--color-primary)] hover:underline">
                                    <span className="block font-mono text-xs text-gray-500">{row.reference}</span>
                                    {row.name}
                                </Link>
                            ),
                        },
                        {
                            field: 'source',
                            label: 'From',
                            render: (row) => (row.source === 'workbook' ? `Workbook tab, ${row.import ?? 'import'}` : row.filtered ? 'Part of the matrix' : 'The matrix'),
                        },
                        { field: 'lines_count', label: 'Rows', width: '5rem' },
                        {
                            field: 'auditor',
                            label: 'Auditor',
                            render: (row) => (
                                <>
                                    {row.auditor ?? 'Not recorded'}
                                    {row.recorded_later && <span className="block text-xs text-gray-500">Recorded later</span>}
                                </>
                            ),
                        },
                        { field: 'sent_on', label: 'Sent', render: (row) => (row.sent_on ? formatDate(row.sent_on) : 'Not recorded') },
                        { field: 'created_by', label: 'Kept by' },
                    ]}
                    data={snapshots.data}
                    emptyMessage="No snapshot yet. Take one from the matrix, or import a workbook with a “Sent to auditor” tab."
                />
                <Pagination paginator={snapshots} />
            </div>
        </AuthenticatedLayout>
    );
}

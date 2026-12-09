import SelectInput from '@/Components/SelectInput';
import { useForm } from '@inertiajs/react';

/**
 * IC-DM-02: the ICFR deficiency classification beside severity.
 * Mirrors ControlException::suggestDeficiencyClassification() — a
 * starting point only; the user's choice wins.
 */
export function suggestClassification(severity, keyControl = false) {
    if (!severity) return '';
    if (severity === 'Critical' && keyControl) return 'material_weakness';
    if (severity === 'Critical' || (severity === 'High' && keyControl)) return 'significant_deficiency';
    return 'control_deficiency';
}

export function classificationLabel(options, value) {
    return options.find((o) => o.value === value)?.label ?? null;
}

/** Inline editor on the exception page; read-only when the user cannot update. */
export default function DeficiencyClassification({ exception, options = [], canEdit = false }) {
    const form = useForm({ deficiency_classification: exception.deficiency_classification ?? '' });
    const label = classificationLabel(options, exception.deficiency_classification);
    const suggested = suggestClassification(exception.severity, !!exception.control?.is_key_control);

    if (!canEdit) {
        return label ?? <span className="text-gray-400">Not classified</span>;
    }

    const save = (value) => {
        form.transform(() => ({ deficiency_classification: value || null }));
        form.setData('deficiency_classification', value);
        form.patch(route('exceptions.classify', exception.id), { preserveScroll: true });
    };

    return (
        <span className="mt-1 block">
            <SelectInput
                aria-label="Deficiency classification"
                value={form.data.deficiency_classification}
                disabled={form.processing}
                onChange={(e) => save(e.target.value)}
            >
                <option value="">Not classified</option>
                {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </SelectInput>
            {!exception.deficiency_classification && suggested && (
                <span className="mt-1 block text-xs text-gray-500">
                    Suggested from severity: {classificationLabel(options, suggested)}{' '}
                    <button type="button" className="text-[var(--color-primary)] hover:underline" onClick={() => save(suggested)}>
                        Use it
                    </button>
                </span>
            )}
            {form.errors.deficiency_classification && (
                <span className="mt-1 block text-xs text-[var(--color-error)]">{form.errors.deficiency_classification}</span>
            )}
        </span>
    );
}

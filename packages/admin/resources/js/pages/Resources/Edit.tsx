import * as React from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import { LoaderCircle, Trash2 } from 'lucide-react';
import { useBreadcrumbs } from '@/components/app/breadcrumbs';
import { PageHeader } from '@/components/app/page-header';
import { forTargets, useConfirm } from '@/components/resources/confirm';
import type { FieldValue } from '@/components/resources/fields';
import { FormSections } from '@/components/resources/form-sections';
import { InfoCards } from '@/components/resources/info-cards';
import { ResourcePathContext } from '@/components/resources/resource-context';
import type { ActionInfo, InfoCard, ResourceInfo, SectionInfo } from '@/components/resources/types';
import { Button } from '@/components/ui/button';
import { adminUrl } from '@/lib/admin-url';
import { t } from '@/lib/i18n';
import { resourceFormKey, savedValues } from '@/lib/resource-form';
import { withSlugs } from '@/lib/slug-from';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';

interface Props {
    resource: ResourceInfo;
    record: { id: string | number; key: string; title: string } | null;
    sections: SectionInfo[];
    values: Record<string, FieldValue>;
    editVersion: string | null;
    /** trash: deleting moves it to the trash, where it can be restored. */
    can: { delete: boolean; trash?: boolean };
    /** The resource's own Delete (a row action keyed "delete", with its questions), if it has one. */
    deleteAction?: ActionInfo | null;
    /** Read-only cards beside the form (Resource::aside()). */
    aside?: InfoCard[];
}

const editVersionHeader = 'X-Sunrice-Edit-Version';

export default function ResourceEdit(props: Props) {
    // A new form per record: creating one opens its edit page with a fresh form, not what was typed.
    return <ResourceForm key={resourceFormKey(props.resource, props.record)} {...props} />;
}

function ResourceForm({ resource, record, sections, values, editVersion, can, deleteAction = null, aside = [] }: Props) {
    const base = adminUrl(resource.path);
    const title = record ? record.title : t('New :resource', { resource: resource.singularLabel.toLowerCase() });
    useBreadcrumbs([{ label: resource.label, href: base }, { label: title }]);
    const [confirm, confirmDialog] = useConfirm();
    const form = useForm<Record<string, FieldValue>>(values);
    const [loadedVersion, setLoadedVersion] = React.useState(editVersion);
    // Creating: fields filled from another one (slugFrom) follow it until typed in.
    const typed = React.useRef(new Set<string>());
    const fields = React.useMemo(() => sections.flatMap((section) => section.fields), [sections]);
    const change = (name: string, value: FieldValue) => {
        if (record) {
            form.setData(name, value);
            return;
        }
        if (fields.some((field) => field.name === name && field.slugFrom)) typed.current.add(name);
        form.setData((data) => withSlugs(fields, data, name, value, typed.current) as Record<string, FieldValue>);
    };

    const save = () => {
        if (form.processing) return;
        if (record) {
            // Saved: the server's values are the new data and baseline (a password typed isn't kept).
            form.put(`${base}/${record.key}`, { preserveScroll: true, headers: loadedVersion ? { [editVersionHeader]: loadedVersion } : {}, onSuccess: (page) => {
                const fresh = savedValues(page.props as Record<string, unknown>, form.data);
                if (typeof page.props.editVersion === 'string') setLoadedVersion(page.props.editVersion);
                form.setDefaults(fresh);
                form.setData(fresh);
            } });
        } else {
            form.post(base, { onSuccess: () => form.setDefaults() });
        }
    };
    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        save();
    };
    useUnsavedChanges(form.isDirty, save);

    const remove = () => {
        if (!record) return;
        if (!deleteAction) {
            confirm(can.trash ? t('Move :title to the trash? You can restore it.', { title: record.title }) : t('Delete :title? This can\'t be undone.', { title: record.title }),
                () => router.delete(`${base}/${record.key}`), { label: can.trash ? t('Move to trash') : t('Delete'), destructive: true });
            return;
        }
        // The dialog stays open until the action is accepted; then the list opens.
        confirm(deleteAction.confirm, (answers) => new Promise<boolean>((resolve) => router.post(`${base}/${record.key}/actions/delete`, answers, {
            onSuccess: () => resolve(true), onError: () => resolve(false),
        })), { label: deleteAction.label, destructive: true, fields: forTargets(deleteAction.fields, [record.id]) });
    };

    const page = (
        <form onSubmit={submit} className="flex max-w-5xl min-w-0 flex-1 flex-col gap-6">
            <Head title={title} />
            {confirmDialog}

            <PageHeader
                title={title}
                back={{ href: base, label: t('Back to :resource', { resource: resource.label.toLowerCase() }) }}
                actions={
                    <>
                        {(can.delete || deleteAction) && (
                            <Button type="button" variant="outline" size="icon" className="text-destructive" aria-label={t('Delete :title', { title })} onClick={remove}>
                                <Trash2 />
                            </Button>
                        )}
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <LoaderCircle className="animate-spin" />}
                            {record ? t('Save') : t('Create :resource', { resource: resource.singularLabel.toLowerCase() })}
                        </Button>
                    </>
                }
            />

            {form.errors[editVersionHeader] && (
                <p role="alert" className="rounded-lg border border-destructive p-3 text-sm text-destructive">{form.errors[editVersionHeader]}</p>
            )}

            <ResourcePathContext value={resource.path}>
                <FormSections sections={sections} data={form.data} saved={record ? values : undefined} errors={form.errors} storageKey={`sunrice:resource:${resource.key}`} onChange={change} />
            </ResourcePathContext>
        </form>
    );
    if (aside.length === 0) return page;

    return (
        <div className="flex flex-col gap-6 xl:flex-row xl:items-start">
            {page}
            {/* xl:mt-16: level with the first card, below the page header (h-10 + gap-6). */}
            <InfoCards cards={aside} className="xl:sticky xl:top-24 xl:mt-16 xl:w-80 xl:shrink-0" />
        </div>
    );
}

import * as React from 'react';
import { Skeleton } from '@/components/ui/skeleton';
import type { ImageStyle } from '@/lib/image-presets';

/** A button of the toolbar that `hideTools` can leave out (images have `images`). */
export type RichTextTool = 'bold' | 'italic' | 'underline' | 'strike' | 'code' | 'h2' | 'h3' | 'bulletList' | 'orderedList' | 'quote' | 'divider' | 'link';

export interface RichTextEditorProps {
    id: string;
    /** The HTML. */
    value: string;
    /** The new HTML, or null when the text is empty. */
    onChange: (html: string | null) => void;
    /** The document direction, or auto for prose in an unknown language. */
    direction?: 'auto' | 'ltr' | 'rtl';
    invalid?: boolean;
    /** The label's id, for the editing area's name. */
    labelledBy?: string;
    /** Offer images from the media library (needs sunrice.media.view). */
    images?: boolean;
    /** The image styles editors may turn on (config sunrice-admin.rich_text.image_classes, the fields' `imageStyles`); none: no Style buttons. */
    imageStyles?: ImageStyle[];
    /**
     * Buttons to leave out of the toolbar, for a text whose server doesn't keep what they make. Only the
     * buttons: what the text holds already, or someone pastes, is the server's to clean.
     */
    hideTools?: RichTextTool[];
    /** Enable audience tools when the panel supplies roles. */
    audienceControls?: boolean;
    disabled?: boolean;
}

/* TipTap and ProseMirror are large: their chunk loads when an editor first shows, never with the panel's main script. */
const Editor = React.lazy(() => import('./rich-text-editor').then((module) => ({ default: module.RichTextEditor })));

/**
 * The panel's rich text editor: headings, lists, quotes, code, links and
 * media library images, the formatting the server keeps when it sanitises
 * the HTML (the RichText resource field, the CMS's rich text fields).
 */
export function RichTextEditor(props: RichTextEditorProps) {
    return (
        <React.Suspense fallback={<Skeleton className="h-48 w-full" />}>
            <Editor {...props} />
        </React.Suspense>
    );
}

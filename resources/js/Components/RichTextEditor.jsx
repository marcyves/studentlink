import Icon from '@/Components/Icon';
import { useT } from '@/i18n';
import Placeholder from '@tiptap/extension-placeholder';
import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { useEffect, useRef, useState } from 'react';

function normalizeHref(value) {
    const raw = value.trim();

    if (raw === '') {
        return '';
    }

    if (/^(https?:\/\/|mailto:)/i.test(raw)) {
        return raw;
    }

    if (/^[a-z][a-z0-9+.-]*:/i.test(raw) || raw.startsWith('//')) {
        return null;
    }

    return `https://${raw.replace(/^\/+/, '')}`;
}

function ToolButton({ label, active = false, onClick, children }) {
    return (
        <button
            type="button"
            title={label}
            aria-label={label}
            aria-pressed={active}
            onMouseDown={(event) => event.preventDefault()}
            onClick={onClick}
            className={`inline-flex h-8 min-w-8 items-center justify-center rounded-md px-1.5 text-sm font-medium ${
                active
                    ? 'bg-primary-container text-white'
                    : 'text-on-surface/80 hover:bg-primary-container/10'
            }`}
        >
            {children}
        </button>
    );
}

export default function RichTextEditor({
    id,
    value,
    onChange,
    placeholder,
    contentClassName = '',
}) {
    const t = useT();
    const emitted = useRef(value ?? '');
    const [linkOpen, setLinkOpen] = useState(false);
    const [linkUrl, setLinkUrl] = useState('');
    const [linkError, setLinkError] = useState(false);

    const editor = useEditor({
        extensions: [
            StarterKit.configure({
                heading: { levels: [2, 3] },
                blockquote: false,
                code: false,
                codeBlock: false,
                horizontalRule: false,
                strike: false,
                trailingNode: false,
                underline: false,
                link: {
                    openOnClick: false,
                    autolink: true,
                    linkOnPaste: true,
                    defaultProtocol: 'https',
                    HTMLAttributes: {
                        rel: 'noopener noreferrer',
                        target: '_blank',
                    },
                    isAllowedUri: (url, { defaultValidate }) =>
                        defaultValidate(url) && /^(https?:|mailto:)/i.test(url),
                },
            }),
            Placeholder.configure({
                placeholder: placeholder || '',
            }),
        ],
        content: value || '',
        editorProps: {
            attributes: {
                id,
                role: 'textbox',
                'aria-multiline': 'true',
                class: `outline-none ${contentClassName}`,
            },
        },
        onUpdate: ({ editor: current }) => {
            const html = current.getHTML();
            emitted.current = html;
            onChange(html);
        },
    });

    const active = useEditorState({
        editor,
        selector: ({ editor: current }) => {
            if (!current) {
                return {
                    h2: false,
                    h3: false,
                    bold: false,
                    italic: false,
                    bullet: false,
                    ordered: false,
                    link: false,
                };
            }

            return {
                h2: current.isActive('heading', { level: 2 }),
                h3: current.isActive('heading', { level: 3 }),
                bold: current.isActive('bold'),
                italic: current.isActive('italic'),
                bullet: current.isActive('bulletList'),
                ordered: current.isActive('orderedList'),
                link: current.isActive('link'),
            };
        },
    });

    useEffect(() => {
        if (!editor) {
            return;
        }

        const incoming = value ?? '';

        if (incoming === emitted.current) {
            return;
        }

        emitted.current = incoming;
        editor.commands.setContent(incoming, { emitUpdate: false });
    }, [editor, value]);

    const applyLink = () => {
        if (!editor) {
            return;
        }

        const href = normalizeHref(linkUrl);

        if (href === null) {
            setLinkError(true);
            return;
        }

        setLinkError(false);

        if (href === '') {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
        } else {
            editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
        }

        setLinkOpen(false);
    };

    const openLink = () => {
        if (!editor) {
            return;
        }

        if (linkOpen) {
            setLinkOpen(false);
            return;
        }

        setLinkError(false);
        setLinkUrl(editor.getAttributes('link').href || 'https://');
        setLinkOpen(true);
    };

    return (
        <div className="rich-text-editor mt-1 overflow-hidden rounded-studentlink border border-gray-300 bg-card shadow-sm focus-within:border-primary-container focus-within:ring-1 focus-within:ring-primary-container">
            <div className="flex flex-wrap items-center gap-1 border-b border-gray-300 bg-surface-container/50 px-2 py-1.5">
                <ToolButton
                    label={t('Titre 2')}
                    active={active?.h2}
                    onClick={() => editor?.chain().focus().toggleHeading({ level: 2 }).run()}
                >
                    H2
                </ToolButton>
                <ToolButton
                    label={t('Titre 3')}
                    active={active?.h3}
                    onClick={() => editor?.chain().focus().toggleHeading({ level: 3 }).run()}
                >
                    H3
                </ToolButton>
                <ToolButton
                    label={t('Gras')}
                    active={active?.bold}
                    onClick={() => editor?.chain().focus().toggleBold().run()}
                >
                    <Icon name="format_bold" className="text-lg" />
                </ToolButton>
                <ToolButton
                    label={t('Italique')}
                    active={active?.italic}
                    onClick={() => editor?.chain().focus().toggleItalic().run()}
                >
                    <Icon name="format_italic" className="text-lg" />
                </ToolButton>
                <ToolButton
                    label={t('Liste à puces')}
                    active={active?.bullet}
                    onClick={() => editor?.chain().focus().toggleBulletList().run()}
                >
                    <Icon name="format_list_bulleted" className="text-lg" />
                </ToolButton>
                <ToolButton
                    label={t('Liste numérotée')}
                    active={active?.ordered}
                    onClick={() => editor?.chain().focus().toggleOrderedList().run()}
                >
                    <Icon name="format_list_numbered" className="text-lg" />
                </ToolButton>
                <ToolButton label={t('Lien')} active={active?.link || linkOpen} onClick={openLink}>
                    <Icon name="link" className="text-lg" />
                </ToolButton>
            </div>

            {linkOpen && (
                <div className="space-y-1 border-b border-gray-300 px-2 py-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <input
                            type="text"
                            value={linkUrl}
                            onChange={(event) => {
                                setLinkUrl(event.target.value);
                                setLinkError(false);
                            }}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    applyLink();
                                }

                                if (event.key === 'Escape') {
                                    event.preventDefault();
                                    setLinkOpen(false);
                                }
                            }}
                            placeholder="https://"
                            aria-label={t('Adresse du lien')}
                            className="min-w-[12rem] flex-1 rounded-md border-gray-300 bg-card text-sm text-on-surface shadow-sm focus:border-primary-container focus:ring-primary-container"
                        />
                        <button
                            type="button"
                            onClick={applyLink}
                            className="text-sm font-medium text-primary-container"
                        >
                            {t('Appliquer')}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                editor?.chain().focus().extendMarkRange('link').unsetLink().run();
                                setLinkOpen(false);
                                setLinkError(false);
                            }}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Retirer le lien')}
                        </button>
                    </div>
                    {linkError && (
                        <p className="text-sm text-red-600">
                            {t('Indiquez une adresse http, https ou mailto.')}
                        </p>
                    )}
                </div>
            )}

            <EditorContent editor={editor} />
        </div>
    );
}

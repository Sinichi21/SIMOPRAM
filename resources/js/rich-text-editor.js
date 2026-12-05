document.addEventListener('alpine:init', () => {
    Alpine.data('richTextEditor', options => {
        let editor;
        let unwatch;
        let disposed = false;
        let toHtml;
        return {
            ready: false,
            failed: false,
            expanded: false,
            revision: 0,

            async init() {
                await this.$nextTick();
                if (disposed || !this.$refs.surface) return;
                toHtml = value => {
                    if (/<(?:\/?[a-z][a-z0-9:-]*(?:\s|\/?>)|!--|!doctype)/i.test(value)) {
                        // The server supplies sanitized initial HTML. Tiptap also parses through its schema.
                        return value;
                    }
                    const node = document.createElement('div');
                    node.textContent = value;
                    return '<p>' + node.innerHTML.replace(/\r\n?|\n/g, '<br>') + '</p>';
                };
                try {
                    const { createEditor } = await import('./rich-text-editor-kit.js');
                    if (disposed) return;
                    const initial = options.autosaveField ? toHtml(this.$refs.fallback.value) : this.$refs.initial.innerHTML;
                    editor = createEditor(options.placeholder, {
                        element: this.$refs.surface,
                        content: initial,
                        editable: !options.disabled && !options.readonly,
                        editorProps: {
                            attributes: {
                                id: options.id, role: 'textbox', 'aria-multiline': 'true',
                                'aria-labelledby': options.id + '-label',
                                'aria-describedby': [options.id + '-error', options.hasHelp && options.id + '-help'].filter(Boolean).join(' '),
                                'aria-required': String(options.required), 'aria-readonly': String(options.readonly),
                                'aria-disabled': String(options.disabled),
                            },
                        },
                        onTransaction: () => { this.revision++; },
                        onUpdate: ({ editor }) => {
                            const value = editor.isEmpty ? '' : editor.getHTML();
                            if (options.model && !options.autosaveField) this.$wire.$set(options.model, value, false);
                            if (this.$refs.fallback) this.$refs.fallback.value = value;
                            if (options.autosaveField) this.$refs.fallback.dispatchEvent(new Event('input', { bubbles: true }));
                        },
                    });
                    if (options.model && !options.autosaveField) {
                        unwatch = this.$wire.$watch(options.model, value => {
                            const next = String(value ?? '');
                            if (next !== editor.getHTML() && !(next === '' && editor.isEmpty)) {
                                editor.commands.setContent(toHtml(next), { emitUpdate: false });
                            }
                        });
                    }
                    this.ready = true;
                } catch (error) {
                    editor?.destroy();
                    editor = undefined;
                    this.failed = true;
                    console.error('Editor teks gagal dimuat', error);
                }
            },

            restoreAutosaveValue() {
                if (editor) editor.commands.setContent(toHtml(this.$refs.fallback.value), { emitUpdate: false });
            },

            destroy() {
                disposed = true;
                unwatch?.();
                editor?.destroy();
            },

            active(action) {
                return this.revision >= 0 && Boolean(editor?.isActive(action));
            },

            heading() {
                if (!this.ready || this.active('paragraph')) return 'paragraph';
                return [2, 3, 4].find(level => editor.isActive('heading', { level })) ?? 'paragraph';
            },

            format(event) {
                const value = event.target.value;
                const chain = editor.chain().focus();
                if (value === 'paragraph') chain.setParagraph().run();
                else chain.setHeading({ level: Number(value) }).run();
            },

            align(event) {
                if (event.target.value) editor.chain().focus().setTextAlign(event.target.value).run();
                event.target.value = '';
            },

            color(event, background) {
                const chain = editor.chain().focus();
                if (background) chain.setBackgroundColor(event.target.value).run();
                else chain.setColor(event.target.value).run();
            },

            command(action) {
                const chain = editor.chain().focus();
                const commands = {
                    bold: 'toggleBold', italic: 'toggleItalic', underline: 'toggleUnderline', strike: 'toggleStrike',
                    bulletList: 'toggleBulletList', orderedList: 'toggleOrderedList', blockquote: 'toggleBlockquote',
                    horizontalRule: 'setHorizontalRule', undo: 'undo', redo: 'redo',
                };
                if (commands[action]) chain[commands[action]]().run();
                else if (action === 'clear') chain.unsetAllMarks().clearNodes().run();
                else if (action === 'table') chain.insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run();
                else if (action === 'link') {
                    const value = window.prompt('Alamat tautan (kosongkan untuk menghapus)', editor.getAttributes('link').href ?? '');
                    if (value === null) return;
                    if (value.trim()) chain.extendMarkRange('link').setLink({ href: value.trim() }).run();
                    else chain.extendMarkRange('link').unsetLink().run();
                } else if (action === 'indent' || action === 'outdent') {
                    if (editor.isActive('listItem')) {
                        chain[action === 'indent' ? 'sinkListItem' : 'liftListItem']('listItem').run();
                    } else {
                        const type = editor.isActive('heading') ? 'heading' : 'paragraph';
                        const level = (editor.getAttributes(type).indent ?? 0) + (action === 'indent' ? 1 : -1);
                        chain.updateAttributes(type, { indent: Math.max(0, Math.min(3, level)) }).run();
                    }
                }
            },

            table(action) {
                editor.chain().focus()[action]().run();
            },
        };
    });
}, { once: true });

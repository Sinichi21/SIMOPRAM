import { Editor, Extension } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TableKit } from '@tiptap/extension-table';
import { BackgroundColor, Color, TextStyle } from '@tiptap/extension-text-style';
import TextAlign from '@tiptap/extension-text-align';
import Placeholder from '@tiptap/extension-placeholder';

const BlockIndent = Extension.create({
    name: 'blockIndent',
    addGlobalAttributes() {
        return [{
            types: ['paragraph', 'heading'],
            attributes: {
                indent: {
                    default: 0,
                    parseHTML: element => Number(element.dataset.indent) || 0,
                    renderHTML: ({ indent }) => indent ? { 'data-indent': indent } : {},
                },
            },
        }];
    },
});

export function createEditor(placeholder, options) {
    return new Editor({
        extensions: [
            StarterKit.configure({
                heading: { levels: [2, 3, 4] },
                code: false,
                codeBlock: false,
                link: { openOnClick: false, defaultProtocol: 'https' },
            }),
            TextStyle, Color, BackgroundColor, BlockIndent,
            TextAlign.configure({ types: ['heading', 'paragraph'] }),
            TableKit.configure({ table: { resizable: false } }),
            Placeholder.configure({ placeholder }),
        ],
        ...options,
    });
}

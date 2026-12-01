import { basicSetup } from 'codemirror';
import { json } from '@codemirror/lang-json';
import { indentWithTab } from '@codemirror/commands';
import { EditorState } from '@codemirror/state';
import { EditorView, keymap } from '@codemirror/view';

window.syncPolicyEditor = (reopen) => ({
    editor: null,
    error: '',
    open() {
        this.error = '';
        this.$refs.dialog.showModal();
        if (this.editor) this.editor.destroy();
        this.editor = new EditorView({
            state: EditorState.create({
                doc: this.$refs.policy.value,
                extensions: [
                    basicSetup, json(), keymap.of([indentWithTab]), EditorView.lineWrapping,
                    EditorView.contentAttributes.of({ 'aria-label': 'Pair policies JSON' }),
                ],
            }),
            parent: this.$refs.editor,
        });
        this.editor.focus();
    },
    save() {
        const value = this.editor.state.doc.toString();
        try {
            JSON.parse(value);
        } catch (error) {
            this.error = `Invalid JSON: ${error.message}`;
            this.editor.focus();
            return;
        }
        this.$refs.policy.value = value;
        this.$refs.form.requestSubmit();
    },
    init() {
        if (reopen) this.$nextTick(() => this.open());
    },
    destroy() {
        if (this.editor) this.editor.destroy();
    },
});

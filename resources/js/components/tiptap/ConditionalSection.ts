import { findParentNode, Node } from '@tiptap/core';
import type { Node as ProseMirrorNode } from '@tiptap/pm/model';
import { liftTarget } from '@tiptap/pm/transform';
import { VueNodeViewRenderer } from '@tiptap/vue-3';

import {
    parseCondition,
    serializeCondition,
    type StoredCondition,
} from '@/lib/conditionFilters';

import ConditionalSectionView from './ConditionalSectionView.vue';

export interface ConditionalSectionStorage {
    /** The node view calls this when the author asks to edit a condition. */
    onEditRequest: (pos: number) => void;
}

declare module '@tiptap/core' {
    interface Commands<ReturnType> {
        conditionalSection: {
            setConditionalSection: (value: StoredCondition) => ReturnType;
            updateConditionalSection: (
                pos: number,
                value: StoredCondition,
            ) => ReturnType;
            unsetConditionalSection: (pos?: number) => ReturnType;
        };
    }

    interface Storage {
        conditionalSection: ConditionalSectionStorage;
    }
}

/**
 * A block group that only some contacts see. It loads and saves
 * `<div data-bm-condition="…">`. The server compiles the value into Liquid.
 */
export const ConditionalSection = Node.create<
    Record<string, never>,
    ConditionalSectionStorage
>({
    name: 'conditionalSection',

    group: 'block',

    content: 'block+',

    defining: true,

    isolating: false,

    addStorage() {
        return { onEditRequest: () => {} };
    },

    addAttributes() {
        return {
            condition: {
                default: [],
                parseHTML: (element) =>
                    parseCondition(
                        element.getAttribute('data-bm-condition') ?? '',
                    ),
                renderHTML: (attributes) => ({
                    'data-bm-condition': serializeCondition(
                        attributes.condition,
                    ),
                }),
            },
        };
    },

    parseHTML() {
        return [{ tag: 'div[data-bm-condition]', priority: 100 }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['div', HTMLAttributes, 0];
    },

    // The editor shows a header. The saved HTML comes from renderHTML only.
    addNodeView() {
        return VueNodeViewRenderer(ConditionalSectionView);
    },

    addCommands() {
        const isSection = (node: ProseMirrorNode | null | undefined) =>
            node?.type.name === this.name;

        return {
            setConditionalSection:
                (value) =>
                ({ commands }) =>
                    commands.wrapIn(this.name, { condition: value }),

            updateConditionalSection:
                (pos, value) =>
                ({ tr, dispatch }) => {
                    const node = tr.doc.nodeAt(pos);

                    if (!isSection(node)) {
                        return false;
                    }

                    if (dispatch) {
                        tr.setNodeMarkup(pos, undefined, {
                            ...node!.attrs,
                            condition: value,
                        });
                    }

                    return true;
                },

            // Lifts every child out of the section, so the text stays.
            unsetConditionalSection:
                (pos) =>
                ({ tr, state, dispatch }) => {
                    const start =
                        pos ?? findParentNode(isSection)(state.selection)?.pos;
                    const node =
                        start === undefined ? null : tr.doc.nodeAt(start);

                    if (start === undefined || !isSection(node)) {
                        return false;
                    }

                    const range = tr.doc
                        .resolve(start + 1)
                        .blockRange(tr.doc.resolve(start + node!.nodeSize - 1));
                    const target = range ? liftTarget(range) : null;

                    if (!range || target === null) {
                        return false;
                    }

                    if (dispatch) {
                        tr.lift(range, target);
                    }

                    return true;
                },
        };
    },
});

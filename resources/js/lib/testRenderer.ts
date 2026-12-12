import { createRenderer } from 'vue';

export function createTestRenderer() {
    return createRenderer<object, object>({
        createComment: () => ({}),
        createElement: () => ({}),
        createText: () => ({}),
        insert: () => {},
        remove: () => {},
        patchProp: () => {},
        setElementText: () => {},
        setText: () => {},
        parentNode: () => null,
        nextSibling: () => null,
    });
}

export function mountComposable<T>(setup: () => T) {
    let state!: T;
    const app = createTestRenderer().createApp({
        setup() {
            state = setup();
            return () => null;
        },
    });
    app.mount({});
    return { state, unmount: () => app.unmount() };
}

import type { InjectionKey, ShallowRef } from 'vue';

export const questHintTarget: InjectionKey<ShallowRef<HTMLElement | null>> =
    Symbol('questHintTarget');

export function questDestination(
    step: { url: string; anchor: string | null },
    stepId?: string,
) {
    const url = new URL(step.url, 'http://localhost');
    if (stepId) url.searchParams.set('quest', stepId);
    if (!url.hash && step.anchor) url.hash = step.anchor;
    return url.pathname + url.search + url.hash;
}

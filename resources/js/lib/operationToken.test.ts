import { expect, it, vi } from 'vite-plus/test';
import { operationToken } from './operationToken';

it('creates a version 4 operation token when randomUUID is unavailable', () => {
    vi.stubGlobal('crypto', {
        getRandomValues: (bytes: Uint8Array) => bytes.fill(0xff),
    });
    try {
        expect(operationToken()).toBe('ffffffff-ffff-4fff-bfff-ffffffffffff');
    } finally {
        vi.unstubAllGlobals();
    }
});

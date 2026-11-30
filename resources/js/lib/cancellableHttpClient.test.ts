import { http, HttpCancelledError } from '@inertiajs/core';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { CancellableHttpClient } from './cancellableHttpClient';

const sent: TestXhr[] = [];
const handlers: (() => void)[] = [];

class TestXhr {
    headers: Record<string, string> = {};
    status = 200;
    responseText = '{"component":"Dashboard","props":{"serverNow":"fresh"}}';
    onabort?: () => void;
    onload?: () => void;
    upload = {};

    open() {}
    setRequestHeader(name: string, value: string) {
        this.headers[name] = value;
    }
    getAllResponseHeaders() {
        return 'x-inertia: true\r\ncontent-type: application/json';
    }
    send() {
        sent.push(this);
    }
    abort() {
        this.onabort?.();
    }
}

beforeEach(() => {
    sent.length = 0;
    vi.stubGlobal('XMLHttpRequest', TestXhr);
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-token' });
});

afterEach(() => {
    for (const remove of handlers.splice(0)) remove();
    vi.unstubAllGlobals();
});

it('never sends an Inertia request cancelled during the adapter microtask before dispatch', async () => {
    const controller = new AbortController();
    const request = new CancellableHttpClient().request({
        method: 'get',
        url: '/dashboard',
        signal: controller.signal,
    });
    controller.abort();
    // Let the real Inertia adapter process its asynchronous request handlers.
    await Promise.resolve();
    expect(sent).toHaveLength(0);
    await expect(request).rejects.toBeInstanceOf(HttpCancelledError);
});

it('checks cancellation after asynchronous request handlers without sending or processing a response', async () => {
    let release: () => void = () => {};
    const pending = new Promise<void>((resolve) => {
        release = resolve;
    });
    handlers.push(
        http.onRequest(async (config) => {
            await pending;
            return config;
        }),
    );
    const processed = vi.fn((response) => response);
    handlers.push(http.onResponse(processed));
    const controller = new AbortController();
    const request = new CancellableHttpClient().request({
        method: 'get',
        url: '/dashboard',
        signal: controller.signal,
    });
    const result = request.catch((error: unknown) => error);
    controller.abort();
    release();
    for (let turn = 0; turn < 5; turn++) await Promise.resolve();

    expect(sent).toHaveLength(0);
    expect(await result).toBeInstanceOf(HttpCancelledError);
    expect(processed).not.toHaveBeenCalled();
});

it('retains native partial-request headers, response handling and in-flight cancellation', async () => {
    const client = new CancellableHttpClient();
    const controller = new AbortController();
    const config = {
        method: 'get' as const,
        url: '/dashboard',
        headers: {
            'X-Inertia': 'true',
            'X-Inertia-Partial-Data': 'cooldowns,serverNow',
            'X-Inertia-Partial-Component': 'Dashboard',
        },
    };
    const request = client.request(config);
    await Promise.resolve();
    expect(sent[0]?.headers).toEqual({
        ...config.headers,
        'X-XSRF-TOKEN': 'csrf-token',
        'X-Requested-With': 'XMLHttpRequest',
    });
    sent[0]?.onload?.();
    await expect(request).resolves.toEqual({
        status: 200,
        data: '{"component":"Dashboard","props":{"serverNow":"fresh"}}',
        headers: { 'x-inertia': 'true', 'content-type': 'application/json' },
    });

    const aborted = client.request({ ...config, signal: controller.signal });
    await Promise.resolve();
    expect(sent).toHaveLength(2);
    controller.abort();
    await expect(aborted).rejects.toBeInstanceOf(HttpCancelledError);
});

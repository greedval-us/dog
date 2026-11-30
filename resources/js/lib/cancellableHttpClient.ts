import {
    HttpCancelledError,
    XhrHttpClient,
    type HttpRequestConfig,
    type HttpResponse,
} from '@inertiajs/core';

export class CancellableHttpClient extends XhrHttpClient {
    protected override doRequest(
        config: HttpRequestConfig,
    ): Promise<HttpResponse> {
        // Inertia 3.7.1 awaits request handlers before attaching its abort listener.
        // Recheck here so cancellation during those awaits cannot send a request.
        if (config.signal?.aborted) {
            return Promise.reject(
                new HttpCancelledError('Request was cancelled', config.url),
            );
        }
        return super.doRequest(config);
    }
}

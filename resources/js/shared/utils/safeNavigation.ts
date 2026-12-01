/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

export function resolveSameOriginUrl(value: string): string | null {
    const candidate = value.trim();
    if (candidate === '') return null;

    try {
        const url = new URL(candidate, window.location.origin);
        if (url.origin !== window.location.origin) return null;
        if (url.protocol !== 'http:' && url.protocol !== 'https:') return null;
        return url.href;
    } catch {
        return null;
    }
}

export function openSameOriginUrl(value: string): boolean {
    const url = resolveSameOriginUrl(value);
    if (!url) return false;
    window.open(url, '_blank', 'noopener,noreferrer');
    return true;
}

export async function openSameOriginPreview(loadUrl: () => Promise<string>): Promise<void> {
    const preview = window.open('', '_blank');
    if (!preview) throw new Error('The document preview was blocked. Allow popups for AutoERP and try again.');
    preview.opener = null;

    try {
        const url = resolveSameOriginUrl(await loadUrl());
        if (!url) throw new Error('The server returned an invalid document link.');
        preview.location.replace(url);
    } catch (error) {
        preview.close();
        throw error;
    }
}

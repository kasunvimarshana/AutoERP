/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';

export function useRentalReport<Filters extends object, Data>(
    initialFilters: Filters,
    fetchReport: (filters: Filters, signal?: AbortSignal) => Promise<Data>,
) {
    const [appliedFilters, setAppliedFilters] = useState(initialFilters);
    const [data, setData] = useState<Data | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        fetchReport(appliedFilters, controller.signal)
            .then(result => {
                if (!controller.signal.aborted) setData(result);
            })
            .catch(failure => {
                if (!controller.signal.aborted) setError(toApiError(failure));
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
    }, [appliedFilters, fetchReport]);

    function run(filters: Filters) {
        setData(null);
        setError(null);
        setLoading(true);
        setAppliedFilters({ ...filters });
    }

    function hasPendingFilters(filters: Filters) {
        const previous = new Map(Object.entries(appliedFilters));
        const next = new Map(Object.entries(filters));
        return [...new Set([...previous.keys(), ...next.keys()])].some(key => !Object.is(previous.get(key), next.get(key)));
    }

    return { appliedFilters, data, error, hasPendingFilters, loading, run, setError };
}

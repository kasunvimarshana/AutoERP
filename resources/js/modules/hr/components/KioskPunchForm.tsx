/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState } from 'react';
import { AccessDeniedPage } from '@/app/errors/AccessDeniedPage';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { toApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { scanKioskQr } from '../hrApi';
import { hrPermissions } from '../hrPermissions';
import type { EmployeeSummary } from '../hrTypes';
import { EmployeeLookupSelect } from './EmployeeLookupSelect';

export function kioskTokenFromLocation(): string {
    return new URLSearchParams(window.location.hash.slice(1)).get('attendance-qr') ?? '';
}

function readLocation(): Promise<GeolocationCoordinates> {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            reject(new Error('Location is unavailable in this browser.'));
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (position) => resolve(position.coords),
            () => reject(new Error('Could not get your location. Check location permissions.')),
            { timeout: 10000 },
        );
    });
}

export function KioskPunchForm({ selfOnly, onPunch }: { selfOnly: boolean; onPunch?: () => void }) {
    const [employee, setEmployee] = useState<EmployeeSummary | null>(null);
    const [token, setToken] = useState(kioskTokenFromLocation);
    const [shareLocation, setShareLocation] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [message, setMessage] = useState<string | null>(null);

    useEffect(() => {
        if (kioskTokenFromLocation()) {
            window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        }
    }, []);

    async function punch(punchType: 'in' | 'out') {
        if (!employee || !token.trim() || submitting) return;
        setSubmitting(true);
        setMessage(null);
        try {
            const coords = shareLocation ? await readLocation() : undefined;
            await scanKioskQr({
                employee_id: employee.id,
                qr_token: token.trim(),
                punch_type: punchType,
                latitude: coords?.latitude,
                longitude: coords?.longitude,
            });
            setToken('');
            setMessage(punchType === 'in' ? 'Clocked in.' : 'Clocked out.');
            onPunch?.();
        } catch (error) {
            setMessage(toApiError(error).message);
        } finally {
            setSubmitting(false);
        }
    }

    return (
        <div className="mt-5 space-y-3">
            <EmployeeLookupSelect value={employee} onChange={setEmployee} selfOnly={selfOnly} />
            <label className="block text-sm font-medium">
                Kiosk token
                <input className="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 dark:border-gray-700 dark:bg-gray-900" value={token} onChange={(event) => setToken(event.target.value)} />
            </label>
            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={shareLocation} onChange={(event) => setShareLocation(event.target.checked)} />
                Share my location for kiosks with geofencing
            </label>
            <div className="flex gap-2">
                <Button disabled={submitting || !employee || !token.trim()} onClick={() => void punch('in')}>Clock In</Button>
                <Button disabled={submitting || !employee || !token.trim()} onClick={() => void punch('out')}>Clock Out</Button>
            </div>
            {message && <p role="status" className="text-sm">{message}</p>}
        </div>
    );
}

export default function AttendanceKioskPunchPage() {
    const auth = useAuth();
    if (!hasPermission(auth, hrPermissions.attendancePunch)) return <AccessDeniedPage />;

    return (
        <section className="mx-auto max-w-md rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <h1 className="text-xl font-semibold">Attendance kiosk</h1>
            <KioskPunchForm selfOnly />
        </section>
    );
}

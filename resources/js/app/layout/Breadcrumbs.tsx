/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { Link } from 'react-router-dom';
import { navigationBreadcrumbs } from '@/app/navigation/navigationUtils';
import type { NavigationMatch } from '@/app/navigation/navigationTypes';

export function Breadcrumbs({
    match,
    homePath = '/dashboard',
    homeLabel = 'Dashboard',
}: {
    match: NavigationMatch | null;
    homePath?: string;
    homeLabel?: string;
}) {
    const items = navigationBreadcrumbs(match).filter((item) => item !== 'Dashboard' && item !== homeLabel);

    return (
        <nav aria-label="Breadcrumb" className="min-w-0">
            <ol className="flex min-w-0 items-center gap-2 text-sm text-slate-500">
                <li className={items.length > 0 ? 'hidden shrink-0 sm:block' : undefined}>
                    <Link to={homePath} className="font-medium text-slate-600 transition-colors hover:text-blue-600">{homeLabel}</Link>
                </li>
                {items.map((item, index) => {
                    const current = index === items.length - 1;
                    return (
                        <li key={`${item}-${index}`} className={`${current ? 'flex' : 'hidden sm:flex'} min-w-0 items-center gap-2`}>
                            <span className="hidden text-slate-300 sm:inline" aria-hidden="true">/</span>
                            <span className={`truncate ${current ? 'font-semibold text-slate-800' : 'text-slate-500'}`}
                                aria-current={current ? 'page' : undefined}
                            >{item}</span>
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}

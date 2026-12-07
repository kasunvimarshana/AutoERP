{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
<div class="report-footer">
    <table role="presentation">
        <tr>
            <td>{{ $branding['tenant_name'] ?? $branding['company_name'] }}</td>
            <td class="footer-right">{{ $definition->title }} &middot; {{ count($rows) }} {{ count($rows) === 1 ? 'row' : 'rows' }}</td>
        </tr>
    </table>
</div>

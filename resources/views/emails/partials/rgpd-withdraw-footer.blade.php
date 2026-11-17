{{-- ============ RGPD WITHDRAW LINK ============ --}}
{{-- Reusable footer block for client-facing emails. Renders only when the
     calling service injects rgpd_withdraw_url into the payload, so the same
     partial can be safely included in templates that ever serve dual-purpose
     (client + staff) without leaking into staff emails.
     LF-252: EmailNotificationService::send() adds the link to the client's own
     copy; $formal = true for the emails written in «o senhor» register. --}}
@if(!empty($data['rgpd_withdraw_url']))
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                @if(!empty($formal))
                    Pode <a href="{{ $data['rgpd_withdraw_url'] }}" style="color: #E2A90C; font-weight: bold;">retirar o seu consentimento RGPD</a> a qualquer momento.
                @else
                    Podes <a href="{{ $data['rgpd_withdraw_url'] }}" style="color: #E2A90C; font-weight: bold;">retirar o teu consentimento RGPD</a> a qualquer momento.
                @endif
            </p>
        </td>
    </tr>
@endif

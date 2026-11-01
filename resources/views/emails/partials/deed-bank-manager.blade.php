{{-- LF-1112 — o cartão com os contactos do gestor do banco da escritura. --}}
<tr>
    <td style="padding: 14px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E2A90C; border-radius: 12px;">
            <tr>
                <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.7;">
                    <p style="margin: 0 0 8px; font-size: 12px; color: #E2A90C; font-weight: 900; text-transform: uppercase;">Gestor no banco{{ !empty($data['bank_name']) ? ' — ' . $data['bank_name'] : '' }}</p>
                    @if(!empty($data['bank_manager_name']))<strong>Nome:</strong> {{ $data['bank_manager_name'] }}<br>@endif
                    @if(!empty($data['bank_manager_phone']))<strong>Telefone:</strong> {{ $data['bank_manager_phone'] }}<br>@endif
                    @if(!empty($data['bank_manager_email']))<strong>Email:</strong> <a href="mailto:{{ $data['bank_manager_email'] }}" style="color: #000000;">{{ $data['bank_manager_email'] }}</a>@endif
                </td>
            </tr>
        </table>
    </td>
</tr>

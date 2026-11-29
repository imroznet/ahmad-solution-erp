@if (is_array($verification ?? null) && is_string($verification['qr'] ?? null) && is_string($verification['url'] ?? null) && is_string($verification['code'] ?? null))
    <table cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; margin-top: 10px;">
        <tr>
            <td style="width: 64px; vertical-align: middle; padding: 0;">
                <img src="{{ $verification['qr'] }}" alt="" style="width: 56px; height: 56px;">
            </td>
            <td style="vertical-align: middle; padding: 0 0 0 6px;">
                <p style="margin: 0; font-size: 8px;">This is a system-generated document. Verify it at {{ $verification['url'] }}</p>
                <p style="margin: 0; font-size: 8px;">{{ $verification['code'] }}</p>
            </td>
        </tr>
    </table>
@endif

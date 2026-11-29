@php
    $addressParts = array_values(array_filter(
        is_array($company['address'] ?? null) ? $company['address'] : [],
        fn (mixed $line): bool => is_string($line) && $line !== '',
    ));
    $addressLines = ($company['address_layout'] ?? 'joined') === 'labelled'
        ? $addressParts
        : ($addressParts === [] ? [] : [implode(', ', $addressParts)]);
    $contact = [];
    foreach (['phone', 'email', 'website'] as $key) {
        $value = $company[$key] ?? null;
        if (is_string($value) && $value !== '') {
            $contact[] = $value;
        }
    }
    $identity = [];
    if (is_string($company['tin'] ?? null) && $company['tin'] !== '') {
        $identity[] = 'TIN '.$company['tin'];
    }
    if (is_string($company['bin'] ?? null) && $company['bin'] !== '') {
        $identity[] = 'BIN '.$company['bin'];
    }
    $details = implode(' · ', array_filter([
        implode(' · ', $contact),
        implode(' · ', $identity),
    ]));
    $trading = is_string($company['trading_name'] ?? null) && $company['trading_name'] !== ''
        ? ' ('.$company['trading_name'].')'
        : '';
@endphp
@if (! empty($logo))
    <table cellpadding="0" cellspacing="0" style="border-collapse: collapse; margin: 0;">
        <tr>
            <td style="padding: 0; vertical-align: middle; width: 1%;">
                <img src="{{ $logo }}" alt="" style="height: 16.8px; width: auto;">
            </td>
            <td style="padding: 0 0 0 6px; vertical-align: middle;">
                <p class="letterhead-name">{{ $company['legal_name'] }}{{ $trading }}</p>
            </td>
        </tr>
    </table>
@else
    <p class="letterhead-name">{{ $company['legal_name'] }}{{ $trading }}</p>
@endif
@foreach ($addressLines as $addressLine)
    <p class="letterhead-meta">{{ $addressLine }}</p>
@endforeach
@if ($details !== '')
    <p class="letterhead-meta">{{ $details }}</p>
@endif

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $document === null ? 'Document could not be verified' : $document->typeLabel }}</title>
    <style>
        body { margin: 0; font-family: "Segoe UI", Roboto, Arial, sans-serif; background: #f4f6f5; color: #17211c; }
        main { max-width: 36rem; margin: 8vh auto; padding: 1.5rem; background: #fff; border: 1px solid #d5ddd8; }
        h1 { font-size: 1.25rem; margin: 0 0 0.75rem; }
        p { margin: 0 0 0.75rem; line-height: 1.5; }
        dl { margin: 0; }
        dt { margin-top: 0.75rem; color: #5d6b64; font-size: 0.8rem; }
        dd { margin: 0; font-size: 1rem; }
        .void { color: #8a1f1f; font-weight: 700; }
    </style>
</head>
<body>
    <main>
        @if ($document === null)
            <h1>This document could not be verified</h1>
            <p>The code does not match a document stored by AHMAD SOLUTION LTD.</p>
        @else
            <h1>{{ $document->typeLabel }}</h1>
            <p>This code matches a document stored by AHMAD SOLUTION LTD.</p>
            <dl>
                <dt>Number</dt>
                <dd>{{ $document->number }}</dd>
                <dt>Date</dt>
                <dd>{{ $document->date }}</dd>
                <dt>Party</dt>
                <dd>{{ $document->party }}</dd>
                <dt>Status</dt>
                <dd class="{{ $document->status === 'Void' ? 'void' : '' }}">{{ $document->status }}</dd>
                <dt>Totals</dt>
                <dd>
                    @if ($document->totals === [])
                        No money total
                    @else
                        @foreach ($document->totals as $total)
                            <div>{{ $total['label'] }}: {{ $total['value'] }}</div>
                        @endforeach
                    @endif
                </dd>
            </dl>
        @endif
    </main>
</body>
</html>

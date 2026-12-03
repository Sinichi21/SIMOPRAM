<table>
    <thead>
        <tr><th data-type="s" colspan="{{ count($headers) }}">{{ $title }}</th></tr>
        <tr>@foreach ($headers as $header)<th data-type="s">{{ $header }}</th>@endforeach</tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            <tr>@foreach ($row as $value)<td data-type="{{ is_int($value) ? 'n' : 's' }}">{{ $value }}</td>@endforeach</tr>
        @endforeach
    </tbody>
</table>

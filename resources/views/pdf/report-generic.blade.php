@extends('pdf.layouts.report')

@section('content')
    @foreach($sections ?? [] as $section)
        @if(!empty($section['title']))
            <div class="section-title">{{ $section['title'] }}</div>
        @endif

        <table class="data {{ !empty($section['neutral_head']) ? 'neutral-head' : '' }}">
            <thead>
                <tr>
                    @foreach($section['headings'] ?? [] as $idx => $heading)
                        @php $align = $section['alignments'][$idx] ?? 'left'; @endphp
                        <th class="{{ $align === 'center' ? 'text-center' : ($align === 'right' ? 'text-right' : '') }}">
                            {{ $heading }}
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($section['rows'] ?? [] as $row)
                    <tr>
                        @foreach($row as $idx => $cell)
                            @php $align = $section['alignments'][$idx] ?? 'left'; @endphp
                            <td class="{{ $align === 'center' ? 'text-center' : ($align === 'right' ? 'text-right' : '') }}">
                                {{ $cell }}
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ max(1, count($section['headings'] ?? [])) }}" class="text-center text-muted">
                            {{ $section['empty_message'] ?? 'Tidak ada data untuk filter yang dipilih.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @endforeach

    @if(!empty($footnote))
        <div class="footnote">{{ $footnote }}</div>
    @endif
@endsection

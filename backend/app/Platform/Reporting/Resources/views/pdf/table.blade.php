{{--
    A report as a PDF table (ReportOutput): $headers, $rows and optionally $kinds, as reporting::pdf.partials.table
    takes them.
--}}
@extends('reporting::pdf.layout')

@section('content')
    @include('reporting::pdf.partials.table', ['headers' => $headers, 'rows' => $rows, 'kinds' => $kinds ?? []])
@endsection

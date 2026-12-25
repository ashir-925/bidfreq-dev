@extends('front.layout.app')
@section('title', 'Approved Projects · BidFreq')
@section('workspace', 'enabled')
@push('styles')
    <link rel="stylesheet" href="{{ asset('front_assets/pages_css/estimate_request.css') }}">
@endpush
@section('content')
    @include('shared.project_list')
@endsection

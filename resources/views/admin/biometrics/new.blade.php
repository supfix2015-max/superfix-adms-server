@extends('admin.layout')

@section('title', 'New Fingerprints')
@section('page_title', 'New Fingerprints')
@section('page_subtitle', 'Fingerprints received from the office terminal and from branches, waiting for a decision.')

@section('content')
    @include('admin.biometrics.new-fingerprints')
@endsection

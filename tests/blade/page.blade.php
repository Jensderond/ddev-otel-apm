@extends('layout')
@section('content')
{!! wait(20, 'page') !!}
@include('a')
@foreach ([1, 2] as $i)<x-box>{!! wait(8, 'page') !!}</x-box>@endforeach
@each('b', [1, 2, 3], 'x')
@include('tree', ['depth' => 3])
<x-inline-badge>x</x-inline-badge>
@endsection

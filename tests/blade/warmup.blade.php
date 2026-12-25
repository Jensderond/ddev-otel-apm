@extends('warmup-part')
@section('content')@include('warmup-part')<x-warmup>x</x-warmup><x-inline-warmup>x</x-inline-warmup>@each('warmup-part', [1], 'x')@endsection

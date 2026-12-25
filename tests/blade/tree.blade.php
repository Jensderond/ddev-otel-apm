<ul>{!! wait(8, 'tree') !!}@if ($depth > 1) @include('tree', ['depth' => $depth - 1]) @endif{!! wait(9, 'tree') !!}</ul>

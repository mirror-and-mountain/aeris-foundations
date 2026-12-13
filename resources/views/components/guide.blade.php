@props(['name', 'title' => null])
@include('aeris::guides.trigger', ['guide' => $name, 'title' => $title])

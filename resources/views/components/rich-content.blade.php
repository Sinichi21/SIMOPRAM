@props(['value' => null])

<div {{ $attributes->class('simpram-rich-content') }}>{!! \App\Services\RichText::html($value) !!}</div>

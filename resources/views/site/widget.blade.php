<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}"><head><x-head :title="$p->name" :brand="$t->brand_color" /><meta name="robots" content="noindex"></head><body class="bg-transparent p-2">@include('site._search')@include('site._results')<x-flash /></body></html>

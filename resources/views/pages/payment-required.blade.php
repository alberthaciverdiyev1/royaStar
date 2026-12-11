@extends('layouts.app')

@section('title', 'Ödəniş tələb olunur')

@section('content')
    <div class="max-w-[720px] mx-auto px-4 md:px-8 w-full">
        <div class="rounded-3xl border border-[rgb(var(--surface-container-high))] bg-[rgb(var(--surface-container-lowest))] p-8 md:p-12 text-center">
            <span class="material-symbols-outlined text-[rgb(var(--secondary))]" style="font-size: 44px;">payments</span>
            <h1 class="mt-4 text-xl md:text-2xl font-black tracking-tight">Ödəniş tələb olunur</h1>
            <p class="mt-3 text-sm leading-relaxed opacity-70">
                Ödəniş müddətiniz başa çatıb. Xidmətlərdən istifadəyə davam etmək üçün
                ödənişinizi həyata keçirin və statusunuzu yenidən yoxlayın.
            </p>
        </div>
    </div>
@endsection

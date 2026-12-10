@extends('emails.layout')

@section('title', 'Nouveau mot de passe')
@section('header', 'Mot de passe oublié ?')
@section('subtitle', 'Choisissez-en un nouveau en un clic')

@section('action_url', $url)
@section('action_text', 'Choisir un nouveau mot de passe')

@section('content')
<p style="margin:0 0 16px;font-size:15px;color:#374151;">
    Bonjour <strong>{{ $notifiable->first_name ?: $notifiable->name }}</strong>,
</p>

<p style="margin:0 0 16px;font-size:15px;color:#374151;">
    Vous avez demandé à changer le mot de passe de votre compte MenuPro. Cliquez sur le bouton ci-dessous pour en choisir un nouveau.
</p>

<p style="margin:0 0 16px;font-size:14px;color:#6b7280;">
    Ce lien est valable {{ $expire }} minutes. Si le bouton ne marche pas, copiez ce lien dans votre navigateur :<br>
    <a href="{{ $url }}" target="_blank" style="color:#1d4ed8;word-break:break-all;">{{ $url }}</a>
</p>

<p style="margin:0;font-size:14px;color:#6b7280;">
    Vous n'avez rien demandé ? Ignorez simplement cet e-mail : votre mot de passe actuel reste valable.
</p>
@endsection

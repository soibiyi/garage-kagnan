@php
    $client = $intervention->vehicule->client;
    $vehicule = $intervention->vehicule;
    $nomClient = trim(($client->prenom ?? '') . ' ' . ($client->nom ?? ''));
    $nomVehicule = trim(($vehicule->marque ?? '') . ' ' . ($vehicule->modele ?? ''));
    $dateReception = $intervention->date_reception?->format('d/m/Y à H:i');
    $dateValidation = $intervention->date_validation_client?->format('d/m/Y à H:i');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Fiche de diagnostic - {{ $intervention->numero_ot }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0B0F19; margin: 24px; }
        h1 { font-size: 18px; margin: 0 0 4px; color: #0B0F19; }
        h2 { font-size: 11px; margin: 14px 0 5px; padding-bottom: 3px; border-bottom: 2px solid #E11D48; text-transform: uppercase; color: #0B0F19; }
        .sous-titre { color: #8A8D8F; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #0B0F19; padding: 6px; vertical-align: top; text-align: left; }
        th { background: #E11D48; color: #fff; font-size: 9px; text-transform: uppercase; }
        .label { width: 26%; background: #F8FAFC; color: #0B0F19; font-weight: bold; }
        .ressenti { min-height: 74px; padding: 8px; border: 1px solid #0B0F19; background: #F8FAFC; white-space: pre-wrap; }
        .diag td { height: 26px; }
        .signature { height: 72px; vertical-align: bottom; }
        .small { font-size: 8px; color: #8A8D8F; }
        .header-table td { border: 0; padding: 0; }
        .logo { width: 135px; height: auto; }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td style="width: 150px;"><img src="{{ $logo }}" alt="Garage Kagnan" class="logo"></td>
            <td style="vertical-align: middle;">
                <h1>Garage Kagnan — Fiche de diagnostic</h1>
                <div class="sous-titre">Ordre de travail {{ $intervention->numero_ot }} · Généré le {{ now()->format('d/m/Y à H:i') }}</div>
            </td>
        </tr>
    </table>

    <h2>Informations client</h2>
    <table>
        <tr><td class="label">Nom et prénom</td><td>{{ $nomClient ?: '—' }}</td><td class="label">Téléphone</td><td>{{ $client->telephone ?: '—' }}</td></tr>
        <tr><td class="label">E-mail</td><td>{{ $client->email ?: '—' }}</td><td class="label">Adresse</td><td>{{ $client->adresse ?: '—' }}</td></tr>
    </table>

    <h2>Informations véhicule</h2>
    <table>
        <tr><td class="label">Immatriculation</td><td>{{ $vehicule->immatriculation ?: '—' }}</td><td class="label">Marque / modèle</td><td>{{ $nomVehicule ?: '—' }}</td></tr>
        <tr><td class="label">VIN / châssis</td><td>{{ $vehicule->vin ?: '—' }}</td><td class="label">Kilométrage</td><td>{{ number_format((float) $intervention->kilometrage, 0, ',', ' ') }} km</td></tr>
        <tr><td class="label">Date réception</td><td>{{ $dateReception ?: '—' }}</td><td class="label">Siège</td><td>{{ $sieges[$intervention->siege] ?? $intervention->siege }}</td></tr>
    </table>

    <h2>Ressenti du client / Motif de la venue</h2>
    <div class="ressenti">{{ $intervention->ressenti_client ?: '—' }}</div>

    <h2>Constats et orientations techniques</h2>
    <table class="diag">
        <tr><th>Diagnostic</th><th>Urgent</th><th>À prévoir</th></tr>
        @for ($i = 0; $i < 5; $i++)
            <tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
        @endfor
    </table>

    <h2>Validation du client</h2>
    @if ($intervention->validation_client)
        <p>
            Je confirme que le ressenti indiqué ci-dessus est exact et autorise Garage Kagnan à réaliser le diagnostic technique du véhicule.
            Cette fiche est destinée à être signée au moment de la réception.
        </p>
    @else
        <p>Ressenti enregistré. La validation du client n'est pas encore enregistrée.</p>
    @endif
    <table>
        <tr>
            <td class="signature"><strong>Signature du client</strong><br><span class="small">Précédée de la mention « Lu et approuvé »</span></td>
            <td class="signature"><strong>Nom / date</strong><br>{{ $nomClient ?: '—' }}<br>{{ $dateValidation ?: '—' }}</td>
        </tr>
    </table>
    <p class="small">Réceptionniste : {{ $intervention->receptionniste?->name ?: '—' }} · Validation enregistrée dans l'application le {{ $dateValidation ?: '—' }}</p>
</body>
</html>

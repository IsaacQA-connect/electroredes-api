<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cotización {{ $quoteNumber }}</title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 12px; color: #222; margin: 0; padding: 20px; }
        .header { border-bottom: 3px solid #1D53A0; padding-bottom: 12px; margin-bottom: 18px; }
        .company-title { color: #1D53A0; font-size: 20px; font-weight: bold; margin: 0; }
        .company-sub { color: #555; font-size: 11px; margin-top: 3px; }
        .badge { background-color: #C89B48; color: #fff; padding: 4px 10px; font-weight: bold; border-radius: 4px; float: right; font-size: 13px; }
        .client-box { background: #f4f7fb; border-left: 4px solid #1D53A0; padding: 10px 14px; margin-bottom: 18px; }
        .client-box p { margin: 3px 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        th { background-color: #1D53A0; color: #ffffff; text-align: left; padding: 8px; font-size: 11px; }
        td { border-bottom: 1px solid #ddd; padding: 8px; font-size: 11px; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .totals { width: 40%; float: right; border-collapse: collapse; }
        .totals td { border: none; padding: 5px 8px; }
        .total-final { background: #1D53A0; color: #fff; font-weight: bold; font-size: 13px; }
        .footer { clear: both; margin-top: 40px; padding-top: 10px; border-top: 1px solid #ccc; font-size: 10px; color: #666; text-align: center; }
    </style>
</head>
<body>
    <div class="header">
        <span class="badge">COTIZACIÓN {{ $quoteNumber }}</span>
        <p class="company-title">ELECTROREDES MOQUEGUA</p>
        <p class="company-sub">Dirección: Asoc. 8 de diciembre Mz-H1 Lt-8 - San Antonio - Moquegua</p>
        <p class="company-sub">WhatsApp Ventas: 933 437 116 | Fecha de emisión: {{ $date }}</p>
    </div>

    <div class="client-box">
        <p><strong>Cliente / Razón Social:</strong> {{ $client['name'] }}</p>
        <p><strong>Documento ({{ $client['document_type'] ?? 'DOC' }}):</strong> {{ $client['document_number'] ?? 'No especificado' }}</p>
        <p><strong>Teléfono / Contacto:</strong> {{ $client['phone'] ?? 'No especificado' }}</p>
    </div>

    <table>
        <thead>
            <tr>
                <th>CÓDIGO</th>
                <th>DESCRIPCIÓN DEL MATERIAL</th>
                <th class="text-center">UND</th>
                <th class="text-center">CANT.</th>
                <th class="text-right">P. UNIT (S/)</th>
                <th class="text-right">SUBTOTAL (S/)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($items as $item)
            <tr>
                <td>{{ $item['code'] }}</td>
                <td>{{ $item['name'] }}</td>
                <td class="text-center">{{ $item['unit'] }}</td>
                <td class="text-center">{{ $item['quantity'] }}</td>
                <td class="text-right">{{ number_format($item['unit_price'], 2) }}</td>
                <td class="text-right">{{ number_format($item['subtotal'], 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td><strong>OP. GRAVADA:</strong></td>
            <td class="text-right">S/ {{ number_format($subtotal, 2) }}</td>
        </tr>
        <tr>
            <td><strong>IGV (18%):</strong></td>
            <td class="text-right">S/ {{ number_format($igv, 2) }}</td>
        </tr>
        <tr class="total-final">
            <td>TOTAL (INCL. IGV):</td>
            <td class="text-right">S/ {{ number_format($total, 2) }}</td>
        </tr>
    </table>

    <div class="footer">
        Cotización preliminar generada por ElectriBOT. Precios expresados en Soles (S/) sujetos a disponibilidad de stock al momento del cierre en tienda o vía WhatsApp (933437116). Validez de oferta: 5 días calendario.
    </div>
</body>
</html>
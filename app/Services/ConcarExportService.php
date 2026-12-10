<?php

namespace App\Services;

use App\Models\Compra;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class ConcarExportService
{
    private $spreadsheet;
    private $sheet;
    private $row = 4; // CAMBIO 1: Empezamos en la fila 4
    private $comprobanteCounter = 1;

    const CUENTA_IGV = '401111';
    const CUENTA_POR_PAGAR = '421202';
    const CUENTA_DETRACCION = '421203';
    const CUENTA_HONORARIOS = '414102';

    const TIPO_DOC_MAP = [
        '01' => 'FT',
        '03' => 'BK',
        '07' => 'NC',
        '08' => 'ND',
        'RH' => 'RH',
    ];

    public function generate(array $comprasIds, string $fechaInicio, string $fechaFin): string
    {
        $this->spreadsheet = IOFactory::load(public_path('plantilla_compras.xlsx'));
        $this->sheet = $this->spreadsheet->getActiveSheet();

        $compras = Compra::with(['proveedor', 'cuentaContable', 'subdiario'])
            ->whereIn('id', $comprasIds)
            ->whereBetween('fechaEmision', [$fechaInicio, $fechaFin])
            ->orderBy('fechaEmision', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($compras as $compra) {
            $this->processCompra($compra);
        }

        $filename = 'concar_compras_' . Carbon::parse($fechaInicio)->format('Ymd') . '_' .
                    Carbon::parse($fechaFin)->format('Ymd') . '_' . time() . '.xlsx';
        $filepath = storage_path('app/public/' . $filename);

        $writer = IOFactory::createWriter($this->spreadsheet, 'Xlsx');
        $writer->save($filepath);

        return $filename;
    }

    private function processCompra(Compra $compra): void
    {
        $subdiario = $compra->subdiario;
        $cuentaGasto = $compra->cuentaContable;
        $proveedor = $compra->proveedor;

        if (!$subdiario || !$cuentaGasto || !$proveedor) {
            return;
        }

        $mes = Carbon::parse($compra->fechaEmision)->format('m');
        $numeroComprobante = $mes . str_pad($this->comprobanteCounter++, 4, '0', STR_PAD_LEFT);
        $fechaComprobante = Carbon::parse($compra->fechaEmision)->format('d/m/Y');
        $moneda = $compra->moneda === 'USD' ? 'US' : 'SO';
        $glosa = strtoupper($proveedor->razonSocial) . '-' . ($compra->tipoDocumento ?? 'FT') . '-' .
                 ($compra->serie ?? '') . '-' . ($compra->numero ?? '');
        $tipoCambio = $compra->tipoCambio ?? 0;
        $tipoConversion = 'V';
        $flagConversion = 'S';
        $fechaTipoCambio = $compra->tipoCambio > 0 ? $fechaComprobante : '';
        $ruc = $proveedor->numeroDocumentoIdentidad ?? '';

        $tipoDoc = self::TIPO_DOC_MAP[$compra->tipoDocumento ?? '01'] ?? 'FT';

        $numeroDoc = ($compra->serie ?? '') . '-' . ($compra->numero ?? '');
        $fechaDoc = Carbon::parse($compra->fechaEmision)->format('d/m/Y');
        $fechaVencimiento = Carbon::parse($compra->fechaVencimiento ?? $compra->fechaEmision)->format('d/m/Y');
        $glosaDetalle = mb_substr($glosa, 0, 30);

        $tieneIgv = $compra->igv > 0;
        $tieneDetraccion = ($compra->montoDetraccion ?? 0) > 0;
        $esReciboHonorarios = ($compra->tipoDocumentoIdentidad ?? '') === 'RH' ||
                              str_contains(strtoupper($compra->tipoDocumento ?? ''), 'RH');

        if ($esReciboHonorarios) {
            $this->addReciboHonorarios(
                $subdiario->codigo, $numeroComprobante, $fechaComprobante, $moneda, $glosa,
                $tipoCambio, $tipoConversion, $flagConversion, $fechaTipoCambio,
                $cuentaGasto->cuenta, $ruc, $tipoDoc, $numeroDoc, $fechaDoc, $fechaVencimiento,
                $glosaDetalle, $compra->total
            );
        } elseif ($tieneIgv && $tieneDetraccion) {
            $this->addFacturaConDetraccion(
                $subdiario->codigo, $numeroComprobante, $fechaComprobante, $moneda, $glosa,
                $tipoCambio, $tipoConversion, $flagConversion, $fechaTipoCambio,
                $cuentaGasto->cuenta, $ruc, $tipoDoc, $numeroDoc, $fechaDoc, $fechaVencimiento,
                $glosaDetalle, $compra->subTotal, $compra->igv, $compra->total, $compra->montoDetraccion
            );
        } elseif ($tieneIgv) {
            $this->addFacturaSimple(
                $subdiario->codigo, $numeroComprobante, $fechaComprobante, $moneda, $glosa,
                $tipoCambio, $tipoConversion, $flagConversion, $fechaTipoCambio,
                $cuentaGasto->cuenta, $ruc, $tipoDoc, $numeroDoc, $fechaDoc, $fechaVencimiento,
                $glosaDetalle, $compra->subTotal, $compra->igv, $compra->total
            );
        } else {
            $this->addFacturaSinIgv(
                $subdiario->codigo, $numeroComprobante, $fechaComprobante, $moneda, $glosa,
                $tipoCambio, $tipoConversion, $flagConversion, $fechaTipoCambio,
                $cuentaGasto->cuenta, $ruc, $tipoDoc, $numeroDoc, $fechaDoc, $fechaVencimiento,
                $glosaDetalle, $compra->total
            );
        }
    }

    // Helper para crear arrays vacíos hasta la columna AO (40 elementos en total desde B)
    private function getEmptyTail(): array
    {
        // Desde la columna X (índice 22) hasta la AO (índice 39) son 18 columnas vacías por defecto
        return array_fill(0, 18, '');
    }

    private function addFacturaSimple($subDiario, $numComp, $fechaComp, $moneda, $glosa,
        $tipoCambio, $tipoConv, $flagConv, $fechaTC, $cuentaGasto, $ruc, $tipoDoc, $numDoc,
        $fechaDoc, $fechaVenc, $glosaDetalle, $subtotal, $igv, $total): void
    {
        // Línea 1: Gasto en el DEBE
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, $cuentaGasto, $ruc, '100', 'D', $subtotal, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()));

        // Línea 2: IGV en el DEBE (CON Tasa IGV 18 en columna AO)
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_IGV, '', '0', 'D', $igv, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()), true, 18); // true = aplicar formato numérico, 18 = valor para AO

        // Línea 3: Cuenta por Pagar en el HABER
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_POR_PAGAR, $ruc, '0', 'H', $total, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, $fechaVenc, '', $glosaDetalle
        ], $this->getEmptyTail()));
    }

    private function addFacturaConDetraccion($subDiario, $numComp, $fechaComp, $moneda, $glosa,
        $tipoCambio, $tipoConv, $flagConv, $fechaTC, $cuentaGasto, $ruc, $tipoDoc, $numDoc,
        $fechaDoc, $fechaVenc, $glosaDetalle, $subtotal, $igv, $total, $detraccion): void
    {
        // Línea 1: Gasto en el DEBE
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, $cuentaGasto, $ruc, '100', 'D', $subtotal, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()));

        // Línea 2: IGV en el DEBE (CON Tasa IGV 18 en columna AO)
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_IGV, '', '0', 'D', $igv, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()), true, 18);

        // Línea 3: Cuenta por Pagar en el HABER
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_POR_PAGAR, $ruc, '0', 'H', $total, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, $fechaVenc, '', $glosaDetalle
        ], $this->getEmptyTail()));

        // Línea 4: Ajuste de Detracción en el DEBE
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_POR_PAGAR, $ruc, '0', 'D', $detraccion, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, $fechaVenc, '', $glosaDetalle
        ], $this->getEmptyTail()));

        // Línea 5: Cuenta de Detracción por Pagar en el HABER
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_DETRACCION, $ruc, '0', 'H', $detraccion, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, $fechaVenc, '', $glosaDetalle
        ], $this->getEmptyTail()));
    }

    private function addFacturaSinIgv($subDiario, $numComp, $fechaComp, $moneda, $glosa,
        $tipoCambio, $tipoConv, $flagConv, $fechaTC, $cuentaGasto, $ruc, $tipoDoc, $numDoc,
        $fechaDoc, $fechaVenc, $glosaDetalle, $total): void
    {
        // Línea 1: Gasto en el DEBE
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, $cuentaGasto, $ruc, '100', 'D', $total, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()));

        // Línea 2: Cuenta por Pagar en el HABER
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_POR_PAGAR, $ruc, '0', 'H', $total, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, $fechaVenc, '', $glosaDetalle
        ], $this->getEmptyTail()));
    }

    private function addReciboHonorarios($subDiario, $numComp, $fechaComp, $moneda, $glosa,
        $tipoCambio, $tipoConv, $flagConv, $fechaTC, $cuentaGasto, $ruc, $tipoDoc, $numDoc,
        $fechaDoc, $fechaVenc, $glosaDetalle, $total): void
    {
        // Línea 1: Gasto en el DEBE
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, $cuentaGasto, $ruc, '100', 'D', $total, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()));

        // Línea 2: Honorarios por Pagar en el HABER
        $this->addRow(array_merge([
            $subDiario, $numComp, $fechaComp, $moneda, $glosa, $tipoCambio, $tipoConv, $flagConv,
            $fechaTC, self::CUENTA_HONORARIOS, $ruc, '0', 'H', $total, 0, 0,
            $tipoDoc, $numDoc, $fechaDoc, '', '', $glosaDetalle
        ], $this->getEmptyTail()));
    }

    /**
     * @param array $data Datos de la fila (debe tener 22 elementos base + 18 vacíos = 40 total)
     * @param bool $hasTasaIgv Si es true, aplica formato numérico a la columna AO
     * @param mixed $tasaIgv Valor a poner en la columna AO (ej. 18)
     */
    private function addRow(array $data, bool $hasTasaIgv = false, $tasaIgv = ''): void
    {
        $colIndex = 2; // Empezamos en la Columna B

        foreach ($data as $value) {
            $colLetter = Coordinate::stringFromColumnIndex($colIndex);
            
            // Si llegamos a la columna AO (índice 41) y es una fila con IGV, inyectamos el valor 18
            if ($colIndex === 41 && $hasTasaIgv) {
                $this->sheet->setCellValue($colLetter . $this->row, $tasaIgv);
                // Aplicar formato numérico para que Concar lo lea como número y no como texto
                $this->sheet->getStyle($colLetter . $this->row)->getNumberFormat()->setFormatCode('0');
            } else {
                $this->sheet->setCellValue($colLetter . $this->row, $value);
            }
            
            $colIndex++;
        }

        $lastColIndex = 2 + count($data) - 1;
        $lastColLetter = Coordinate::stringFromColumnIndex($lastColIndex);

        $this->sheet->getStyle('B' . $this->row . ':' . $lastColLetter . $this->row)->applyFromArray([
            'font' => ['size' => 9],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'CCCCCC'],
                ],
            ],
        ]);

        $this->sheet->getStyle('N' . $this->row . ':P' . $this->row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $this->sheet->getStyle('N' . $this->row . ':P' . $this->row)->getNumberFormat()->setFormatCode('#,##0.00');

        $this->row++;
    }
}
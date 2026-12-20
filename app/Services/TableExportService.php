<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use DateTimeInterface;

class TableExportService
{
    /**
     * @param  array{title?: string, company?: ?string, currency?: ?string, filters?: array<string, string>}  $meta
     */
    public function download(array $sections, string $format, array $meta = [])
    {
        foreach ($sections as &$section) {
            $section['rows'] = array_map(fn ($row) => array_map([$this, 'display'], $row), $section['rows']);
        }
        unset($section);
        $generatedAt = now();
        $meta += ['title' => __('Filtered data export'), 'company' => null, 'currency' => null, 'filters' => []];
        $filename = \Illuminate\Support\Str::slug($meta['title']) ?: 'export';
        $filename .= '-'.$generatedAt->format('Y-m-d-His');

        if ($format === 'pdf') {
            return response()->streamDownload(fn () => print(Pdf::loadView('exports.tables', [
                'sections' => $sections, 'generatedAt' => $generatedAt, 'meta' => $meta,
            ])->setPaper('a4', 'landscape')->output()), $filename.'.pdf', ['Content-Type' => 'application/pdf']);
        }

        if ($format === 'xlsx') {
            return $this->xlsx($sections, $meta, $generatedAt, $filename.'.xlsx');
        }

        return response()->streamDownload(function () use ($sections) {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            foreach ($sections as $section) {
                if (count($sections) > 1) {
                    fputcsv($stream, [$this->csvCell($section['title'])]);
                }
                fputcsv($stream, array_map(fn ($label) => $this->csvCell(__($label)), array_values($section['columns'])));
                foreach ($section['rows'] as $row) {
                    fputcsv($stream, array_map([$this, 'csvCell'], $row));
                }
                if (count($sections) > 1) {
                    fputcsv($stream, []);
                }
            }
            fclose($stream);
        }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Lines describing the export: when, for whom, in what currency and with which filters. */
    public static function metaLines(array $meta, \DateTimeInterface $generatedAt): array
    {
        $lines = [__('Generated: :date', ['date' => $generatedAt->format('Y-m-d H:i:s')])];
        if (! empty($meta['company'])) {
            $lines[] = __('Prepared by: :company', ['company' => $meta['company']]);
        }
        if (! empty($meta['currency'])) {
            $lines[] = __('Currency: :currency', ['currency' => $meta['currency']]);
        }
        $lines[] = empty($meta['filters'])
            ? __('Filters: none (all matching records)')
            : __('Filters: :filters', ['filters' => collect($meta['filters'])->map(fn ($value, $label) => $label.' = '.$value)->implode('; ')]);

        return $lines;
    }

    private function xlsx(array $sections, array $meta, \DateTimeInterface $generatedAt, string $filename)
    {
        $path = tempnam(sys_get_temp_dir(), 'export');
        $writer = new \OpenSpout\Writer\XLSX\Writer;
        $writer->openToFile($path);
        $bold = (new \OpenSpout\Common\Entity\Style\Style)->setFontBold();

        foreach (array_values($sections) as $index => $section) {
            $sheet = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', (string) $section['title']) ?: 'Sheet', 0, 31));

            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([$this->csvCell((string) $meta['title'])], $bold));
            foreach (self::metaLines($meta, $generatedAt) as $line) {
                $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([$this->csvCell($line)]));
            }
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([]));
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(array_map(fn ($label) => $this->csvCell(__($label)), array_values($section['columns'])), $bold));
            foreach ($section['rows'] as $row) {
                // Numbers stay numeric so the sheet can total them; text is protected from formulas.
                $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(array_map(
                    fn ($cell) => is_numeric($cell) && ! preg_match('/^0\d/', (string) $cell) ? $cell + 0 : $this->csvCell((string) $cell),
                    $row,
                )));
            }
        }
        $writer->close();

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function display(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? __('Yes') : __('No');
        }
        if (is_array($value)) {
            return implode(', ', array_map([$this, 'display'], $value));
        }

        return is_scalar($value) ? strip_tags((string) $value) : '';
    }

    private function csvCell(string $value): string
    {
        // Prevent text cells being interpreted as spreadsheet formulas.
        return preg_match('/^[\s\x00-\x1F]*[=+@-]/u', $value) ? "'".$value : $value;
    }
}

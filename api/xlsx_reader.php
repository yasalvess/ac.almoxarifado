<?php
declare(strict_types=1);
/**
 * Leitor XLSX mínimo, sem dependências externas (ZipArchive + XMLReader).
 * Lê valores (não fórmulas) de cada aba e devolve linhas como listas indexadas pela coluna (0 = A).
 */
final class XlsxReader
{
    private ZipArchive $zip;
    private string $path;
    /** @var array<int,string> */
    private array $shared = [];
    /** @var array<string,string> nome da aba => caminho interno */
    private array $sheets = [];

    public function __construct(string $path, int $maxUncompressed = 300 * 1024 * 1024)
    {
        $this->path = $path;
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('O arquivo enviado não é uma planilha .xlsx válida.');
        }
        $total = 0;
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $st = $this->zip->statIndex($i);
            $total += (int)($st['size'] ?? 0);
            if ($total > $maxUncompressed) throw new InvalidArgumentException('A planilha é grande demais para importação.');
        }
        if ($this->zip->locateName('xl/workbook.xml') === false) {
            throw new InvalidArgumentException('O arquivo enviado não é uma planilha .xlsx válida.');
        }
        $this->loadWorkbook();
        $this->loadSharedStrings();
    }

    /** @return string[] */
    public function sheetNames(): array { return array_keys($this->sheets); }

    private function xml(string $inner): XMLReader
    {
        $r = new XMLReader();
        if (!$r->open('zip://' . $this->path . '#' . $inner, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new InvalidArgumentException('Não foi possível ler a estrutura da planilha.');
        }
        return $r;
    }

    private function loadWorkbook(): void
    {
        $rels = [];
        $relXml = $this->zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relXml !== false) {
            $r = new XMLReader();
            $r->XML($relXml, 'UTF-8', LIBXML_NONET);
            while ($r->read()) {
                if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'Relationship') {
                    $target = (string)$r->getAttribute('Target');
                    $target = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
                    $rels[(string)$r->getAttribute('Id')] = $target;
                }
            }
        }
        $r = $this->xml('xl/workbook.xml');
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'sheet') {
                $id = $r->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships') ?? $r->getAttribute('r:id');
                $name = (string)$r->getAttribute('name');
                if ($id !== null && isset($rels[$id])) $this->sheets[$name] = $rels[$id];
            }
        }
        $r->close();
    }

    private function loadSharedStrings(): void
    {
        if ($this->zip->locateName('xl/sharedStrings.xml') === false) return;
        $r = $this->xml('xl/sharedStrings.xml');
        $cur = null; $depthSi = -1;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'si') { $cur = ''; $depthSi = $r->depth; if ($r->isEmptyElement) { $this->shared[] = ''; $cur = null; } continue; }
            if ($cur !== null && $r->nodeType === XMLReader::ELEMENT && $r->localName === 't') {
                // ignora texto fonético (rPh)
                $cur .= $r->readString();
                continue;
            }
            if ($cur !== null && $r->nodeType === XMLReader::ELEMENT && $r->localName === 'rPh') { $r->next(); continue; }
            if ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'si' && $r->depth === $depthSi) { $this->shared[] = $cur; $cur = null; }
        }
        $r->close();
    }

    private static function colIndex(string $ref): int
    {
        $n = 0;
        for ($i = 0, $l = strlen($ref); $i < $l; $i++) {
            $c = ord($ref[$i]);
            if ($c < 65 || $c > 90) break;
            $n = $n * 26 + ($c - 64);
        }
        return $n - 1;
    }

    /**
     * Percorre as linhas da aba chamando $fn(array $cells, int $rowNumber).
     * Valores: string para texto, float para número, bool para booleano.
     */
    public function eachRow(string $sheet, callable $fn): void
    {
        if (!isset($this->sheets[$sheet])) throw new InvalidArgumentException('Aba não encontrada: ' . $sheet);
        $r = $this->xml($this->sheets[$sheet]);
        $row = null; $rowNum = 0; $col = -1; $type = 'n'; $val = null; $inCell = false;
        while ($r->read()) {
            $nt = $r->nodeType; $ln = $r->localName;
            if ($nt === XMLReader::ELEMENT) {
                if ($ln === 'row') {
                    $row = []; $col = -1;
                    $rowNum = (int)($r->getAttribute('r') ?? ($rowNum + 1));
                    if ($r->isEmptyElement) { $fn([], $rowNum); $row = null; }
                } elseif ($ln === 'c' && $row !== null) {
                    $ref = $r->getAttribute('r');
                    $col = $ref !== null ? self::colIndex($ref) : $col + 1;
                    $type = $r->getAttribute('t') ?? 'n';
                    $val = null; $inCell = !$r->isEmptyElement;
                } elseif ($inCell && $ln === 'v') {
                    $val = $r->readString();
                } elseif ($inCell && $ln === 'is') {
                    $val = '';
                    $depth = $r->depth;
                    while ($r->read() && !($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'is' && $r->depth === $depth)) {
                        if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 't') $val .= $r->readString();
                    }
                }
            } elseif ($nt === XMLReader::END_ELEMENT) {
                if ($ln === 'c' && $inCell) {
                    $inCell = false;
                    if ($val !== null) $row[$col] = $this->convert($type, $val);
                } elseif ($ln === 'row' && $row !== null) {
                    $fn($row, $rowNum); $row = null;
                }
            }
        }
        $r->close();
    }

    private function convert(string $type, string $raw): string|float|bool
    {
        switch ($type) {
            case 's': return $this->shared[(int)$raw] ?? '';
            case 'b': return $raw === '1';
            case 'str': case 'inlineStr': case 'e': return $raw;
            default:
                return is_numeric($raw) ? (float)$raw : $raw;
        }
    }
}

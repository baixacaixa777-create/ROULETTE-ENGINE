<?php

declare(strict_types=1);

namespace RouletteEngine\Telegram;

final class TelegramFormatter
{
    public function __construct(
        private readonly string $statisticsUrl = '',
        private readonly string $methodologyUrl = '',
    ) {
        foreach ([$statisticsUrl, $methodologyUrl] as $url) {
            if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL)
                || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https')) {
                throw new \InvalidArgumentException('Telegram button URLs must be valid HTTPS URLs.');
            }
        }
    }

    public function observedResult(int $number, ?int $column, int $sampleSize, array $counts, int $zeros): string
    {
        return $this->frame(
            '🎲 <b>RESULTADO OBSERVADO</b>',
            sprintf(
                'Número: <b>%d</b> · Coluna: <b>%s</b>' . "\n" .
                'Amostra recebida: %d rodadas' . "\n" .
                'Colunas 1/2/3: %d / %d / %d · zeros: %d',
                $number,
                $column === null ? 'zero' : (string) $column,
                $sampleSize,
                $counts[1] ?? 0,
                $counts[2] ?? 0,
                $counts[3] ?? 0,
                $zeros
            ),
            'Frequências históricas descritivas; não são probabilidades futuras nem recomendações.'
        );
    }

    public function patternIdentified(string $name, string $description, int $sampleSize): string
    {
        return $this->frame(
            '🔎 <b>PADRÃO ESTATÍSTICO IDENTIFICADO</b>',
            '<b>' . self::escape($name) . '</b>' . "\n" . self::escape($description) .
            "\nAmostra observada: " . $sampleSize . ' rodadas.',
            'Identificação descritiva; não representa sinal ou previsão.'
        );
    }

    public function virtualEvaluation(string $hypothesis, string $mode, array $metrics): string
    {
        return $this->frame(
            '🧪 <b>AVALIAÇÃO VIRTUAL</b>',
            '<b>Hipótese:</b> ' . self::escape($hypothesis) . "\n" .
            '<b>Modo:</b> ' . self::escape($mode) . "\n" .
            'Amostra: ' . (int) ($metrics['trials'] ?? 0) . ' tentativas · acertos: ' .
            (int) ($metrics['hits'] ?? 0) . ' · perdas: ' . (int) ($metrics['losses'] ?? 0) . "\n" .
            'ROI virtual: ' . self::percent($metrics['roi'] ?? null) . ' · drawdown máximo: ' .
            (int) ($metrics['max_drawdown_units'] ?? 0) . ' unidades.',
            'Simulação exclusivamente virtual sobre resultados observados; desempenho passado não prevê resultados futuros.'
        );
    }

    public function directHit(string $hypothesis, string $mode): string
    {
        return $this->frame('✅ <b>ACERTO DIRETO SIMULADO</b>', self::escape($hypothesis) . ' · ' . self::escape($mode), 'Evento registrado somente em simulação virtual.');
    }

    public function g1Hit(string $hypothesis, string $mode, int $stakeUnits): string
    {
        return $this->frame('♻️ <b>RECUPERAÇÃO G1 SIMULADA</b>', self::escape($hypothesis) . ' · ' . self::escape($mode) . "\n" . 'Total apostado virtualmente no ciclo: ' . $stakeUnits . ' unidades.', 'Evento e exposição total contabilizados em simulação virtual; não é recomendação.');
    }

    public function fullLoss(string $hypothesis, string $mode, int $stakeUnits): string
    {
        return $this->frame('🔻 <b>PERDA COMPLETA SIMULADA</b>', self::escape($hypothesis) . ' · ' . self::escape($mode) . "\n" . 'Perda contabilizada: ' . $stakeUnits . ' unidades.', 'Perda integral registrada em simulação virtual.');
    }

    public function partialPerformance(string $period, array $metrics): string
    {
        return $this->frame(
            '📊 <b>PARCIAL DE DESEMPENHO VIRTUAL</b>',
            '<b>Período:</b> ' . self::escape($period) . "\n" .
            'Tentativas: ' . (int) ($metrics['trials'] ?? 0) . ' · acertos: ' . (int) ($metrics['hits'] ?? 0) .
            ' · perdas: ' . (int) ($metrics['losses'] ?? 0) . "\nROI: " . self::percent($metrics['roi'] ?? null) .
            ' · drawdown: ' . (int) ($metrics['max_drawdown_units'] ?? 0) . ' unidades.',
            'Resultado descritivo de simulação; inclui perdas e não constitui previsão.'
        );
    }

    public function dailyReport(string $date, array $metrics): string
    {
        return $this->frame(
            '🗓️ <b>RELATÓRIO DIÁRIO</b>',
            '<b>Data:</b> ' . self::escape($date) . "\n" .
            'Rodadas observadas: ' . (int) ($metrics['rounds'] ?? 0) . "\n" .
            'Simulações: ' . (int) ($metrics['simulations'] ?? 0) . ' · tentativas: ' . (int) ($metrics['trials'] ?? 0) .
            ' · perdas: ' . (int) ($metrics['losses'] ?? 0) . "\nROI virtual: " . self::percent($metrics['roi'] ?? null),
            'Resumo observacional; simulações identificadas como virtuais e sem capacidade preditiva alegada.'
        );
    }

    public function apiUnavailable(string $source, string $errorCode): string
    {
        return $this->frame(
            '⚠️ <b>FONTE DE DADOS INDISPONÍVEL</b>',
            'Não foi possível atualizar os dados de ' . self::escape($source) . ".\n" .
            'Referência técnica: ' . self::escape($errorCode),
            'Nenhum resultado foi inventado. A atualização será retomada em uma próxima consulta.'
        );
    }

    /** Telegram inline keyboard payload; empty URLs produce no empty buttons. */
    public function inlineKeyboard(): array
    {
        $buttons = [];
        if ($this->statisticsUrl !== '') {
            $buttons[] = ['text' => '📈 Estatísticas', 'url' => $this->statisticsUrl];
        }
        if ($this->methodologyUrl !== '') {
            $buttons[] = ['text' => '📚 Metodologia', 'url' => $this->methodologyUrl];
        }
        return $buttons === [] ? [] : ['inline_keyboard' => [array_values($buttons)]];
    }

    private function frame(string $title, string $body, string $note): string
    {
        return '<b>🪶 CORVO DA ROLETA | FREE</b>' . "\n" .
            '━━━━━━━━━━━━━━━━━━' . "\n" .
            $title . "\n\n" . $body . "\n\n" .
            '━━━━━━━━━━━━━━━━━━' . "\n" .
            '<i>' . self::escape($note) . '</i>';
    }

    private static function percent(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value * 100, 2, ',', '.') . '%' : 'n/d';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

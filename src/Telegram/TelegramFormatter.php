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

    public function corvoProjection(int $triggerNumber, array $riskColumns, array $doubleColumns, array $modes = []): string
    {
        return $this->frame(
            '🔎 <b>PROJEÇÃO DO CORVO</b>',
            '🎡 Immersive Roulette' . "\n\n" .
            '🧪 <b>EXPERIMENTAL · VIRTUAL</b> (vantagem não certificada)' . "\n\n" .
            '📊 Modo Duplo: <b>' . self::columns($doubleColumns, ' + ') . '</b>' . "\n\n" .
            '⚠️ Modo Risco: <b>' . self::columns($riskColumns) . '</b>' . "\n\n" .
            self::operationalModeDetails($modes) .
            '🎲 Tentativa virtual até G1; recuperação não é garantida.' . "\n" .
            '⏳ Aguardando próximo resultado...' . "\n\n" .
            'Entrada após: <b>' . $triggerNumber . '</b>',
            'Projeção experimental, sem vantagem comprovada ou garantia. Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    public function corvoDirectWin(int $number, ?int $column, int $streak, ?string $modeId = null): string
    {
        return $this->frame(
            '✅ <b>WIN DIRETO</b>',
            self::modeLine($modeId) . '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n" .
            '🏆 Sequência de WINs: <b>' . $streak . '</b>',
            'Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    public function corvoG1Win(int $number, ?int $column, int $streak, ?string $modeId = null): string
    {
        return $this->frame(
            '✅ <b>WIN G1</b>',
            self::modeLine($modeId) . '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n" .
            '🏆 Sequência de WINs: <b>' . $streak . '</b>' . "\n" .
            'Resultado virtual; um acerto G1 não garante lucro.',
            'Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    public function corvoG1Pending(int $number, ?int $column, ?string $modeId = null): string
    {
        return $this->frame(
            '⚠️ <b>NÃO DEU DIRETO</b>',
            self::modeLine($modeId) . '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n" .
            '🎲 G1 VIRTUAL em avaliação' . "\n" .
            '⏳ Aguardando o próximo resultado.',
            'Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    public function corvoRed(?string $modeId = null): string
    {
        return $this->frame(
            '❌ <b>RED</b>',
            self::modeLine($modeId) . '📊 Encerrando ciclo...' . "\n" .
            '📋 Gerando relatório de desempenho.',
            'Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    public function corvoCycleReport(array $state): string
    {
        $legacy = is_array($state['legacy_totals'] ?? null) ? $state['legacy_totals'] : [];
        $winsDirect = max(0, (int) ($state['wins_direct'] ?? 0) - (int) ($legacy['wins_direct'] ?? 0));
        $winsG1 = max(0, (int) ($state['wins_g1'] ?? 0) - (int) ($legacy['wins_g1'] ?? 0));
        $losses = max(0, (int) ($state['losses'] ?? 0) - (int) ($legacy['losses'] ?? 0));
        $totalWins = $winsDirect + $winsG1;
        $total = $totalWins + $losses;
        $accuracy = $total === 0 ? 'n/d' : number_format($totalWins * 100 / $total, 2, ',', '.') . '%';
        $risk = $state['mode_totals']['modo_risco'] ?? null;
        $riskLine = is_array($risk)
            ? "\n\n⚠️ Modo Risco — direto: " . (int) ($risk['wins_direct'] ?? 0)
                . ' · G1: ' . (int) ($risk['wins_g1'] ?? 0) . ' · RED: ' . (int) ($risk['losses'] ?? 0)
            : '';
        $legacyLine = $legacy === [] ? '' : "\n\n📁 Legado sem confirmação temporal — direto: "
            . (int) ($legacy['wins_direct'] ?? 0) . ' · G1: ' . (int) ($legacy['wins_g1'] ?? 0)
            . ' · RED: ' . (int) ($legacy['losses'] ?? 0);
        return $this->frame(
            '📊 <b>RELATÓRIO DO CORVO</b>',
            '✅ WIN DIRETO: ' . $winsDirect . "\n" .
            '✅ WIN G1: ' . $winsG1 . "\n" .
            '❌ RED: ' . $losses . "\n\n" .
            '🏆 Total de WINs: ' . $totalWins . "\n" .
            '🎯 Assertividade: ' . $accuracy . ' (Modo Duplo, ciclos virtuais confirmados)' . $riskLine . $legacyLine . "\n\n" .
            '🔄 Iniciando novo ciclo...',
            'Resultados virtuais registrados; nem toda projeção registrada é necessariamente publicada. Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    public function deploymentReady(): string
    {
        return $this->frame(
            '👁️ <b>O CORVO ESTÁ DE OLHO!</b>',
            '🎡 Mesa: Immersive Roulette' . "\n" .
            '🟢 Sistema operacional' . "\n" .
            '📡 Monitoramento conectado' . "\n" .
            '🧠 Motor estatístico ativo' . "\n" .
            '🔎 Analisando os últimos resultados...',
            'Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    /** Telegram projection card, separated by hypothesis and exposure mode. */
    public function researchProjection(array $projection): string
    {
        $strategies = $projection['strategies'] ?? [];
        $lines = [];
        foreach ($strategies as $strategyId => $strategy) {
            $risk = $strategy['modes']['modo_risco'] ?? null;
            $double = $strategy['modes']['modo_duplo'] ?? null;
            $lines[] = '<b>' . self::escape((string) $strategyId) . '</b>: risco ' .
                self::columns($risk) . self::modeMetrics($strategy, 'modo_risco') .
                ' · duplo ' . self::columns($double) . self::modeMetrics($strategy, 'modo_duplo');
        }
        return $this->frame(
            '🔭 <b>PROJEÇÃO DE PESQUISA</b>',
            '🧪 Experimental · vantagem não certificada' . "\n" .
                'Base: rodada ' . self::escape((string) ($projection['based_on_round_id'] ?? 'n/d')) . "\n" .
                implode("\n", $lines),
            (string) ($projection['interpretation'] ?? 'Projeções algorítmicas separadas por hipótese.')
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
            'Não foi possível atualizar a fonte: ' . self::escape($source) . ".\n" .
            'Referência técnica: ' . self::escape($errorCode),
            'Nenhum resultado foi inventado. A atualização será retomada em uma próxima consulta.'
        );
    }

    public function corvoAnalyzing(int $number): string
    {
        return $this->frame(
            '🔎 <b>O CORVO ESTÁ ANALISANDO</b>',
            '🧠 Hipóteses experimentais em avaliação.' . "\n" .
            '📊 Nenhuma hipótese com seleção disponível nesta rodada.' . "\n" .
            '⏳ Atualização no próximo resultado válido.' . "\n" .
            'ÚLTIMO NÚMERO: <b>' . $number . '</b>',
            'Sem projeção nesta rodada; frequência não equivale a vantagem estatística.'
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

    private static function columns(mixed $columns, string $separator = '-'): string
    {
        if (!is_array($columns) || $columns === []) {
            return 'indisponível';
        }
        return implode($separator, array_map(static fn (mixed $column): string => (string) (int) $column, $columns));
    }

    private static function columnLabel(?int $column): string
    {
        return $column === null ? 'zero (sem coluna)' : (string) $column;
    }

    private static function modeLine(?string $modeId): string
    {
        return match ($modeId) {
            'modo_risco' => '⚠️ Modo Risco (virtual)' . "\n",
            'modo_duplo' => '📊 Modo Duplo (virtual)' . "\n",
            default => '',
        };
    }

    private static function operationalModeDetails(array $modes): string
    {
        $lines = [];
        foreach (['modo_duplo' => 'Duplo', 'modo_risco' => 'Risco'] as $modeId => $label) {
            $mode = $modes[$modeId] ?? null;
            if (!is_array($mode)) {
                continue;
            }
            $direct = $mode['historical']['direct'] ?? [];
            $interval = $direct['hit_rate_ci95'] ?? null;
            $ci = is_array($interval)
                ? self::percent($interval['lower'] ?? null) . '–' . self::percent($interval['upper'] ?? null)
                : 'n/d';
            $lines[] = '<b>' . $label . ':</b> ' . self::escape((string) ($mode['strategy_id'] ?? 'n/d'))
                . ' · OOS ' . (int) ($direct['trials'] ?? 0)
                . ' · hit ' . self::percent($direct['hit_rate'] ?? null)
                . ' · IC95 ' . $ci . ' · ROI ' . self::percent($direct['roi'] ?? null);
        }
        return $lines === [] ? '' : implode("\n", $lines) . "\n\n";
    }

    private static function modeMetrics(array $strategy, string $mode): string
    {
        $metrics = $strategy['walk_forward_out_of_sample'][$mode] ?? null;
        if (!is_array($metrics) || !is_numeric($metrics['hit_rate'] ?? null)) {
            return ' (OOS n/d)';
        }
        $estimate = $strategy['probability_estimates'][$mode] ?? null;
        $interval = is_array($estimate['empirical_oos_hit_rate_ci95'] ?? null)
            ? sprintf(
                '[%s–%s]',
                self::percent($estimate['empirical_oos_hit_rate_ci95']['lower'] ?? null),
                self::percent($estimate['empirical_oos_hit_rate_ci95']['upper'] ?? null)
            )
            : '[IC95 n/d]';
        $theoretical = self::percent($estimate['uniform_theoretical_hit_rate'] ?? null);
        $random = self::percent($estimate['random_baseline_mean_hit_rate'] ?? null);
        return sprintf(
            ' (OOS %d · hit %s %s · ref %s · MC %s · ROI %s)',
            (int) ($metrics['trials'] ?? 0),
            self::percent($metrics['hit_rate']),
            $interval,
            $theoretical,
            $random,
            self::percent($metrics['roi'] ?? null)
        );
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

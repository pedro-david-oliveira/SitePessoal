<?php
declare(strict_types=1);

/*
 * Recebe as respostas do questionário, guarda-as em CSV e envia um email.
 *
 * O CSV fica FORA do public_html (por defeito em /home/<utilizador>/dados_formulario/),
 * por isso não é acessível pelo browser e não entra no repositório open source.
 */

// ---------------------------------------------------------------- CONFIGURAÇÃO
const EMAIL_DESTINO = 'contacto@pedro-oliveira.dev';
const EMAIL_ORIGEM  = 'contacto@pedro-oliveira.dev';   // deve ser um endereço do próprio domínio
const MAX_POR_HORA  = 8;                               // envios por IP por hora (anti-spam)

// public_html/formulario -> sobe 2 níveis -> /home/<utilizador>
$PASTA_DADOS = dirname(__DIR__, 2) . '/dados_formulario';

const CURSOS = [
    'Curso de Programação Lua',
    'Curso de Programação C# Completo',
    'Engenharia Informática',
    // 'Curso de Física',   // descomentar (e adicionar no index.html) se quiser incluir
];
const PERFIS = [
    'Estudante (Abaixo do ensino superior)',
    'Estudante (Ensino Superior)',
    'Trabalhador (Área de informática)',
    'Trabalhador (Fora da área de Informática)',
    'Entusiasta de informática',
    'Outro',
];
const AJUDOU = ['Sim', 'Não', 'Não tenho a certeza'];
const ENCONTROU = [
    'Pesquisa e recomendação da Udemy',
    'Youtube',
    'Discord',
    'Recomendação de alguém',
    'Outro',
];
const DISCORD = ['Sim', 'Não'];

// Mesmas colunas (e ordem) do CSV exportado do Google Forms
const COLUNAS = [
    'Carimbo de data/hora',
    'Em qual curso(s) você está inscrito? ',
    'Qual o seu nome? (Deve comparecer com o da Udemy) ',
    'Qual a sua idade: (Inserir apenas número)',
    'Qual o seu objetivo com o curso?',
    'O que lhe fez comprar este curso e não outra opção?',
    'Você é:',
    'Considera que o curso lhe ajudou ou beneficiou? ',
    'Como você encontrou o curso?',
    'O que gostaria de ver melhorado no curso?',
    'Você está no servidor do Discord?',
];

// --------------------------------------------------------------------- AUXILIARES
function responder(int $codigo, array $dados): void
{
    http_response_code($codigo);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

function texto($valor, int $max): string
{
    if (!is_string($valor)) {
        return '';
    }
    $valor = trim(str_replace("\0", '', $valor));
    $valor = preg_replace('/\R/u', "\n", $valor) ?? $valor;
    return mb_substr($valor, 0, $max, 'UTF-8');
}

function varias($valor, array $permitidas): array
{
    $res = [];
    if (is_array($valor)) {
        foreach ($valor as $v) {
            if (is_string($v) && in_array($v, $permitidas, true) && !in_array($v, $res, true)) {
                $res[] = $v;
            }
        }
    }
    return $res;
}

function uma($valor, array $permitidas): string
{
    return (is_string($valor) && in_array($valor, $permitidas, true)) ? $valor : '';
}

/* Evita que o Excel/Sheets interprete texto como fórmula (=, +, -, @) */
function seguro_csv(string $s): string
{
    if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) {
        return "'" . $s;
    }
    return $s;
}

function limite_excedido(string $pasta): bool
{
    $fh = @fopen($pasta . '/.limite.json', 'c+');
    if (!$fh) {
        return false;
    }
    flock($fh, LOCK_EX);
    $dados = json_decode(stream_get_contents($fh) ?: '[]', true);
    if (!is_array($dados)) {
        $dados = [];
    }
    $agora = time();
    $chave = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');

    foreach ($dados as $k => $tempos) {
        $dados[$k] = array_values(array_filter((array) $tempos, fn($t) => $t > $agora - 3600));
        if (!$dados[$k]) {
            unset($dados[$k]);
        }
    }
    $excedido = count($dados[$chave] ?? []) >= MAX_POR_HORA;
    if (!$excedido) {
        $dados[$chave][] = $agora;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($dados));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $excedido;
}

// ------------------------------------------------------------------------ PEDIDO
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responder(405, ['ok' => false, 'erro' => 'Método não permitido.']);
}

// Bot: o campo escondido veio preenchido. Finge sucesso e não guarda nada.
if (!empty($_POST['website'])) {
    responder(200, ['ok' => true]);
}

if (empty($_POST['confirmo'])) {
    responder(422, ['ok' => false, 'erro' => 'É necessário confirmar a inscrição num curso pago.']);
}

$cursos = varias($_POST['cursos'] ?? null, CURSOS);
if (!$cursos) {
    responder(422, ['ok' => false, 'erro' => 'Escolha pelo menos um curso.']);
}

$idade = '';
if (isset($_POST['idade']) && $_POST['idade'] !== '') {
    $i = filter_var($_POST['idade'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 120]]);
    if ($i === false) {
        responder(422, ['ok' => false, 'erro' => 'A idade deve ser um número válido.']);
    }
    $idade = (string) $i;
}

$perfil = varias($_POST['perfil'] ?? null, PERFIS);
if (count($perfil) > 1 && in_array('Outro', $perfil, true)) {
    $perfil = ['Outro'];                             // "Outro" não combina com as restantes opções
}
$outroPerfil = texto($_POST['perfil_outro'] ?? '', 200);
if (in_array('Outro', $perfil, true) && $outroPerfil !== '') {
    $perfil = array_map(fn($p) => $p === 'Outro' ? $outroPerfil : $p, $perfil);
}

$encontrou = uma($_POST['encontrou'] ?? null, ENCONTROU);
if ($encontrou === 'Outro') {
    $outro = texto($_POST['encontrou_outro'] ?? '', 200);
    if ($outro !== '') {
        $encontrou = $outro;
    }
}

$agora = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$carimbo = $agora->format('Y/m/d g:i:s') . ' ' . ($agora->format('a') === 'am' ? 'a.m.' : 'p.m.') . ' GMT+0';

$linha = [
    $carimbo,
    implode(';', $cursos),
    texto($_POST['nome'] ?? '', 100),
    $idade,
    texto($_POST['objetivo'] ?? '', 2000),
    texto($_POST['motivo'] ?? '', 2000),
    implode(';', $perfil),
    uma($_POST['ajudou'] ?? null, AJUDOU),
    $encontrou,
    texto($_POST['melhorar'] ?? '', 2000),
    uma($_POST['discord'] ?? null, DISCORD),
];

// ----------------------------------------------------------------------- GUARDAR
if (!is_dir($PASTA_DADOS) && !@mkdir($PASTA_DADOS, 0750, true)) {
    error_log('formulario: não foi possível criar ' . $PASTA_DADOS);
    responder(500, ['ok' => false, 'erro' => 'Erro no servidor. Tente mais tarde.']);
}

if (limite_excedido($PASTA_DADOS)) {
    responder(429, ['ok' => false, 'erro' => 'Demasiados envios. Tente novamente mais tarde.']);
}

$fh = @fopen($PASTA_DADOS . '/respostas.csv', 'a+b');
if (!$fh) {
    error_log('formulario: não foi possível abrir respostas.csv');
    responder(500, ['ok' => false, 'erro' => 'Erro no servidor. Tente mais tarde.']);
}
flock($fh, LOCK_EX);

$tamanho = (int) (fstat($fh)['size'] ?? 0);
if ($tamanho === 0) {
    fwrite($fh, "\xEF\xBB\xBF");                    // BOM para o Excel abrir bem os acentos
    fputcsv($fh, COLUNAS, ',', '"', '');
} else {
    fseek($fh, -1, SEEK_END);
    if (fread($fh, 1) !== "\n") {                    // garante que a nova linha começa numa linha nova
        fwrite($fh, "\n");
    }
}
fputcsv($fh, array_map('seguro_csv', $linha), ',', '"', '');
fflush($fh);
flock($fh, LOCK_UN);
fclose($fh);

// ------------------------------------------------------------------------- EMAIL
$corpo = "Nova resposta ao questionário dos cursos ($carimbo)\n\n";
foreach (COLUNAS as $n => $pergunta) {
    if ($n === 0) {
        continue;
    }
    $resposta = $linha[$n] !== '' ? $linha[$n] : '(sem resposta)';
    $corpo .= trim($pergunta) . "\n" . $resposta . "\n\n";
}
$corpo = wordwrap($corpo, 900, "\n", true);

$assunto = '=?UTF-8?B?' . base64_encode('Nova resposta ao questionário dos cursos') . '?=';
$cabecalhos = 'From: Site Pedro Oliveira <' . EMAIL_ORIGEM . ">\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: text/plain; charset=UTF-8\r\n"
    . 'Content-Transfer-Encoding: 8bit';

// Se o email falhar, a resposta já está guardada: não é erro para quem respondeu.
if (!@mail(EMAIL_DESTINO, $assunto, $corpo, $cabecalhos, '-f' . EMAIL_ORIGEM)) {
    error_log('formulario: falha ao enviar o email de notificação');
}

responder(200, ['ok' => true]);

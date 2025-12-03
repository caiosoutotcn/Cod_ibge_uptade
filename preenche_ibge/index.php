<?php
// Script utilitário para preencher códigos IBGE de usuários no Moodle.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

$context = context_system::instance();

require_login();
require_capability('moodle/site:config', $context);

$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_url(new moodle_url('/local/preenche_ibge/index.php'));
$PAGE->set_title('Preencher códigos IBGE');
$PAGE->set_heading('Preencher códigos IBGE faltantes');

$process = optional_param('process', 0, PARAM_BOOL);
$validrequest = $process && confirm_sesskey();

$shortnames = [
    'cod_ibge' => 'Código IBGE (shortname: cod_ibge)',
    'estado' => 'Estado (shortname: estado)',
    'cidade' => 'Cidade (shortname: cidade)',
];

/**
 * Obtém o ID de um campo personalizado pelo shortname.
 *
 * @param string $shortname
 * @return int|null
 */
function local_preenche_ibge_get_fieldid(string $shortname): ?int {
    global $DB;

    return $DB->get_field('user_info_field', 'id', ['shortname' => $shortname]);
}

/**
 * Tenta descobrir o código IBGE usando a API oficial.
 *
 * @param curl $curl
 * @param string $state
 * @param string $city
 * @return string|null
 */
function local_preenche_ibge_fetch_code(curl $curl, string $state, string $city): ?string {
    $state = trim(core_text::strtoupper($state));
    $city = trim($city);

    if ($state === '' || $city === '') {
        return null;
    }

    $url = 'https://servicodados.ibge.gov.br/api/v1/localidades/municipios';
    $query = ['nome' => $city];
    $options = ['CURLOPT_TIMEOUT' => 10];

    $response = $curl->get($url, $query, $options);
    if ($response === false) {
        return null;
    }

    $payload = json_decode($response, true);
    if (!is_array($payload)) {
        return null;
    }

    foreach ($payload as $item) {
        if (!is_array($item)) {
            continue;
        }
        $uf = $item['microrregiao']['mesorregiao']['UF']['sigla'] ?? '';
        if (core_text::strtoupper($uf) !== $state) {
            continue;
        }

        if (!empty($item['id'])) {
            return (string)$item['id'];
        }
    }

    return null;
}

$fieldids = [];
$fielderrors = [];
foreach ($shortnames as $shortname => $description) {
    $fieldid = local_preenche_ibge_get_fieldid($shortname);
    if (!$fieldid) {
        $fielderrors[] = "Campo personalizado não encontrado: {$description}";
    } else {
        $fieldids[$shortname] = $fieldid;
    }
}

$users = [];
if (!$fielderrors) {
    $sql = "
        SELECT
            u.id AS userid,
            u.firstname,
            u.lastname,
            u.email,
            coddata.id AS coddataid,
            coddata.data AS currentcode,
            statedata.data AS statevalue,
            citydata.data AS cityvalue
        FROM {user} u
        LEFT JOIN {user_info_data} coddata
            ON coddata.userid = u.id AND coddata.fieldid = :codfieldid
        JOIN {user_info_data} statedata
            ON statedata.userid = u.id AND statedata.fieldid = :statefieldid
        JOIN {user_info_data} citydata
            ON citydata.userid = u.id AND citydata.fieldid = :cityfieldid
        WHERE (coddata.data IS NULL OR coddata.data = '')
          AND statedata.data IS NOT NULL AND statedata.data <> ''
          AND citydata.data IS NOT NULL AND citydata.data <> ''
          AND u.deleted = 0
        ORDER BY u.id ASC
    ";

    $users = $DB->get_records_sql($sql, [
        'codfieldid' => $fieldids['cod_ibge'],
        'statefieldid' => $fieldids['estado'],
        'cityfieldid' => $fieldids['cidade'],
    ]);
}

$results = [
    'processed' => 0,
    'updated' => 0,
    'notfound' => 0,
    'errors' => 0,
    'details' => [],
];

if ($validrequest) {
    require_sesskey();
    $curl = new curl();
    $timenow = time();

    foreach ($users as $user) {
        $results['processed']++;
        $state = (string)$user->statevalue;
        $city = (string)$user->cityvalue;

        $code = local_preenche_ibge_fetch_code($curl, $state, $city);

        if (!$code) {
            $results['notfound']++;
            $results['details'][] = (object)[
                'user' => fullname($user),
                'state' => $state,
                'city' => $city,
                'status' => 'Código não localizado para cidade/UF informados.',
            ];
            continue;
        }

        $record = (object)[
            'userid' => $user->userid,
            'fieldid' => $fieldids['cod_ibge'],
            'data' => $code,
            'dataformat' => 0,
            'timemodified' => $timenow,
        ];

        try {
            if ($user->coddataid) {
                $record->id = $user->coddataid;
                $DB->update_record('user_info_data', $record);
            } else {
                $record->timecreated = $timenow;
                $DB->insert_record('user_info_data', $record);
            }

            $results['updated']++;
            $results['details'][] = (object)[
                'user' => fullname($user),
                'state' => $state,
                'city' => $city,
                'status' => "Código preenchido: {$code}",
            ];
        } catch (dml_exception $e) {
            $results['errors']++;
            $results['details'][] = (object)[
                'user' => fullname($user),
                'state' => $state,
                'city' => $city,
                'status' => 'Erro ao salvar: ' . $e->getMessage(),
            ];
        }
    }
}

echo $OUTPUT->header();

if ($fielderrors) {
    foreach ($fielderrors as $error) {
        echo $OUTPUT->notification($error, 'notifyproblem');
    }
} else {
    echo html_writer::tag('p', 'Usuários encontrados com código IBGE vazio: ' . count($users));
}

if ($validrequest) {
    echo $OUTPUT->heading('Resultado da execução', 3);
    $summary = [
        'Total processado' => $results['processed'],
        'Atualizados' => $results['updated'],
        'Não localizados' => $results['notfound'],
        'Erros ao salvar' => $results['errors'],
    ];

    $items = [];
    foreach ($summary as $label => $value) {
        $items[] = "{$label}: {$value}";
    }

    echo html_writer::alist($items);

    if ($results['details']) {
        $table = new html_table();
        $table->head = ['Usuário', 'Estado', 'Cidade', 'Status'];
        foreach ($results['details'] as $detail) {
            $table->data[] = [
                s($detail->user),
                s($detail->state),
                s($detail->city),
                format_text($detail->status, FORMAT_PLAIN),
            ];
        }
        echo html_writer::table($table);
    }
}

if (!$fielderrors && !$validrequest) {
    $url = new moodle_url('/local/preenche_ibge/index.php', [
        'process' => 1,
        'sesskey' => sesskey(),
    ]);
    echo html_writer::start_tag('div', ['class' => 'buttons']);
    echo html_writer::link($url, 'Executar preenchimento agora', ['class' => 'btn btn-primary']);
    echo html_writer::end_tag('div');
} else {
    $url = new moodle_url('/local/preenche_ibge/index.php');
    echo html_writer::div(html_writer::link($url, 'Voltar'), 'buttons');
}

echo $OUTPUT->footer();

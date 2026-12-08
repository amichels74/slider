<?php
require_once 'config.php';
checkAuth();
$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// GET ?campeonato_id=X → list inscricoes for camp
if ($method === 'GET') {
    $campId = $_GET['campeonato_id'] ?? '';
    if (!$campId) jsonResponse([]);
    $stmt = $db->prepare("
        SELECT i.id, i.atleta_id, a.nome, i.tipo, i.status, i.desde, i.retorno
        FROM inscricoes i
        JOIN atletas a ON a.id = i.atleta_id
        WHERE i.campeonato_id = ?
        ORDER BY a.nome
    ");
    $stmt->execute([$campId]);
    jsonResponse($stmt->fetchAll());
}

// POST → upsert mensalistas for a campeonato
// body: { campeonato_id, mensalistas_ids: [], remover_ids: [] }
if ($method === 'POST') {
    $input  = json_decode(file_get_contents('php://input'), true) ?? [];
    $campId = $input['campeonato_id'] ?? '';
    $addIds = $input['mensalistas_ids'] ?? [];
    $remIds = $input['remover_ids'] ?? [];

    if (!$campId) jsonResponse(['erro' => 'campeonato_id obrigatório'], 400);

    $db->beginTransaction();
    try {
        foreach ($addIds as $atlId) {
            $stmt = $db->prepare("SELECT id FROM inscricoes WHERE atleta_id=? AND campeonato_id=?");
            $stmt->execute([$atlId, $campId]);
            if ($stmt->fetch()) {
                $db->prepare("UPDATE inscricoes SET tipo='mensalista', status='ativa' WHERE atleta_id=? AND campeonato_id=?")
                   ->execute([$atlId, $campId]);
            } else {
                $db->prepare("INSERT INTO inscricoes (atleta_id, campeonato_id, tipo, status, desde) VALUES (?, ?, 'mensalista', 'ativa', CURDATE())")
                   ->execute([$atlId, $campId]);
            }
        }
        foreach ($remIds as $atlId) {
            $db->prepare("UPDATE inscricoes SET status='inativa' WHERE atleta_id=? AND campeonato_id=? AND tipo='mensalista' AND status='ativa'")
               ->execute([$atlId, $campId]);
        }
        $db->commit();
        jsonResponse(['ok' => true]);
    } catch (Exception $e) {
        $db->rollBack();
        jsonResponse(['erro' => $e->getMessage()], 500);
    }
}

jsonResponse(['erro' => 'Método não suportado'], 405);

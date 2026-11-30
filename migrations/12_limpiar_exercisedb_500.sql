-- 12_limpiar_exercisedb_500.sql
-- Deja la tabla Ejercicio_ExerciseDB depurada con exactamente 500 ejercicios curados:
--   * 41 ya vinculados a Ejercicio (con GIF descargado)
--   *  4 vinculados a los ejercicios existentes con video .mp4 (IDs 10, 14, 20, 25)
--   * 455 seleccionados y variados (sin duplicados ni ruido), listos para promover
--     automaticamente a Ejercicio con public_html/api/etl_promover_exercisedb.php.
--
-- Seguro de repetir (idempotente) y compatible con cPanel/phpMyAdmin (sin information_schema).
-- No elimina ninguna fila que ya tenga ID_Ejercicio asignado.

START TRANSACTION;

-- 1. Vincular los 4 ejercicios actuales con .mp4 en Ejercicio_ExerciseDB (manteniendo sus .mp4 en Ejercicio)
--    ID 10: Plancha abdominal        <- 2135 (weighted front plank)
--    ID 14: Hip thrust               <- 3562 (barbell glute bridge two legs on bench)
--    ID 20: Jalon agarre cerrado     <- 2616 (cable lateral pulldown with v-bar)
--    ID 25: Face pull                <- 0233 (cable standing rear delt row with rope)
UPDATE `Ejercicio_ExerciseDB`
SET `ID_Ejercicio` = 10
WHERE `exercisedb_id` = '2135'
  AND `ID_Ejercicio` IS NULL
  AND NOT EXISTS (SELECT 1 FROM (SELECT `ID_Ejercicio` FROM `Ejercicio_ExerciseDB` WHERE `ID_Ejercicio` = 10) t);

UPDATE `Ejercicio_ExerciseDB`
SET `ID_Ejercicio` = 14
WHERE `exercisedb_id` = '3562'
  AND `ID_Ejercicio` IS NULL
  AND NOT EXISTS (SELECT 1 FROM (SELECT `ID_Ejercicio` FROM `Ejercicio_ExerciseDB` WHERE `ID_Ejercicio` = 14) t);

UPDATE `Ejercicio_ExerciseDB`
SET `ID_Ejercicio` = 20
WHERE `exercisedb_id` = '2616'
  AND `ID_Ejercicio` IS NULL
  AND NOT EXISTS (SELECT 1 FROM (SELECT `ID_Ejercicio` FROM `Ejercicio_ExerciseDB` WHERE `ID_Ejercicio` = 20) t);

UPDATE `Ejercicio_ExerciseDB`
SET `ID_Ejercicio` = 25
WHERE `exercisedb_id` = '0233'
  AND `ID_Ejercicio` IS NULL
  AND NOT EXISTS (SELECT 1 FROM (SELECT `ID_Ejercicio` FROM `Ejercicio_ExerciseDB` WHERE `ID_Ejercicio` = 25) t);

-- 2. Eliminar las filas no seleccionadas (ruido, duplicados, estiramientos y micro-variantes)
--    Solo borra registros sin vincular (ID_Ejercicio IS NULL) fuera de los 455 elegidos.
DELETE FROM `Ejercicio_ExerciseDB`
WHERE `ID_Ejercicio` IS NULL
  AND `exercisedb_id` NOT IN (
    '0001', '0002', '0003', '0009', '0017', '0019', '0022', '0023', '0024', '0026', '0028', '0029', '0030', '0031', '0033',
    '0035', '0038', '0040', '0041', '0042', '0045', '0046', '0047', '0050', '0051', '0052', '0053', '0054', '0059', '0060',
    '0063', '0067', '0068', '0069', '0073', '0074', '0075', '0076', '0078', '0080', '0082', '0084', '0088', '0090', '0091',
    '0095', '0099', '0101', '0105', '0108', '0111', '0114', '0115', '0116', '0117', '0120', '0122', '0124', '0126', '0127',
    '0139', '0140', '0150', '0151', '0152', '0153', '0154', '0157', '0162', '0165', '0168', '0172', '0175', '0178', '0179',
    '0184', '0185', '0188', '0194', '0195', '0196', '0198', '0201', '0202', '0207', '0210', '0213', '0216', '0219', '0220',
    '0222', '0227', '0228', '0232', '0234', '0235', '0236', '0238', '0240', '0242', '0243', '0244', '0245', '0246', '0247',
    '0248', '0253', '0259', '0260', '0262', '0276', '0277', '0279', '0283', '0284', '0289', '0293', '0295', '0296', '0297',
    '0298', '0299', '0300', '0301', '0302', '0303', '0305', '0307', '0311', '0315', '0319', '0321', '0327', '0328', '0331',
    '0333', '0335', '0336', '0337', '0339', '0340', '0344', '0347', '0349', '0351', '0352', '0361', '0364', '0370', '0371',
    '0372', '0373', '0375', '0376', '0377', '0380', '0381', '0383', '0385', '0386', '0389', '0406', '0407', '0413', '0419',
    '0426', '0431', '0432', '0433', '0437', '0439', '0443', '0445', '0446', '0447', '0450', '0454', '0455', '0458', '0459',
    '0471', '0472', '0473', '0489', '0493', '0496', '0498', '0499', '0501', '0507', '0514', '0517', '0521', '0523', '0524',
    '0527', '0528', '0529', '0530', '0532', '0534', '0535', '0538', '0545', '0546', '0547', '0548', '0549', '0550', '0551',
    '0552', '0554', '0562', '0570', '0572', '0573', '0575', '0576', '0579', '0580', '0581', '0582', '0583', '0584', '0587',
    '0591', '0592', '0593', '0595', '0599', '0600', '0602', '0604', '0605', '0606', '0627', '0631', '0635', '0636', '0648',
    '0651', '0660', '0662', '0664', '0670', '0672', '0677', '0680', '0685', '0688', '0689', '0705', '0709', '0710', '0727',
    '0738', '0741', '0742', '0743', '0748', '0750', '0751', '0753', '0755', '0756', '0757', '0759', '0761', '0762', '0763',
    '0765', '0767', '0768', '0770', '0774', '0776', '0795', '0806', '0808', '0809', '0811', '0814', '0816', '0818', '0826',
    '0841', '0851', '0856', '0859', '0860', '0863', '0864', '0865', '0868', '0871', '0872', '0968', '0976', '0987', '0989',
    '1001', '1010', '1160', '1201', '1253', '1255', '1261', '1269', '1270', '1273', '1299', '1300', '1306', '1313', '1319',
    '1320', '1321', '1322', '1324', '1326', '1328', '1329', '1348', '1350', '1352', '1356', '1359', '1375', '1379', '1380',
    '1383', '1385', '1391', '1396', '1409', '1410', '1412', '1425', '1427', '1437', '1451', '1452', '1457', '1458', '1459',
    '1471', '1489', '1615', '1617', '1624', '1627', '1631', '1632', '1638', '1639', '1641', '1663', '1664', '1675', '1677',
    '1678', '1682', '1683', '1688', '1700', '1717', '1720', '1721', '1722', '1723', '1725', '1728', '1739', '1748', '1749',
    '1751', '1755', '1756', '1759', '1760', '1761', '1763', '1774', '1775', '2133', '2138', '2141', '2144', '2282', '2283',
    '2284', '2285', '2287', '2289', '2292', '2294', '2311', '2329', '2331', '2363', '2368', '2414', '2462', '2611', '2612',
    '2736', '2803', '2807', '3006', '3007', '3010', '3011', '3012', '3017', '3021', '3123', '3149', '3168', '3193', '3195',
    '3200', '3217', '3235', '3237', '3293', '3294', '3295', '3296', '3297', '3302', '3305', '3313', '3360', '3361', '3418',
    '3419', '3420', '3533', '3541', '3542', '3548', '3640', '3663', '3666', '3667', '3671', '3759', '3769', '3785', '3885',
    '3888', '4240', '4241', '4244', '4255'
  );

COMMIT;

-- 3. Verificacion inmediata (esperado antes de correr el ETL: total=500, vinculados=45, pendientes=455)
SELECT
    COUNT(*) AS total_exercisedb,
    SUM(CASE WHEN `ID_Ejercicio` IS NOT NULL THEN 1 ELSE 0 END) AS vinculados,
    SUM(CASE WHEN `ID_Ejercicio` IS NULL THEN 1 ELSE 0 END) AS pendientes_por_promover
FROM `Ejercicio_ExerciseDB`;

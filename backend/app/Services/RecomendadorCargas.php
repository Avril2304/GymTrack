<?php

namespace App\Services;

use App\Models\Historial;

/**
 * Recomendador de series, repeticiones y peso aproximado.
 *
 * Funciona con reglas propias (sin IA) para que el resultado sea estable y explicable:
 *
 *  1. OBJETIVO: sale de la Clase del usuario (su "tipo de entrenamiento"). Cada Clase define
 *     series, repeticiones, % de 1RM (intensidad) y descanso. Ej: Powerlifting = 5x5 al 82%,
 *     Tonificación = 3x15 al 60%.
 *
 *  2. 1RM ESTIMADO (lo máximo que podría levantar una vez):
 *     a) Si el usuario ya registró ese ejercicio, se usa su historial (fórmula de Epley:
 *        1RM = peso x (1 + reps / 30)) sobre la última sesión.
 *     b) Si no, se estima con su perfil:
 *        1RM = peso_referencia x ratio_del_ejercicio x factor_equipo x factor_sexo x factor_edad
 *        - peso_referencia: el peso corporal; si el IMC (peso / altura²) supera 25 se usa un peso
 *          "ajustado" (peso ideal + 40% del excedente), porque la grasa no suma fuerza.
 *        - ratio_del_ejercicio: cuántas veces su peso corporal levanta un principiante con algo de
 *          práctica en ese movimiento (ej: sentadilla 1.0, press de banca 0.75, curl 0.30).
 *        - factor_equipo: mancuerna (por mano) 0.4, polea 0.85, Smith 0.9, barra/máquina 1.
 *        - factor_sexo: mujeres 0.55 en tren superior y 0.75 en tren inferior.
 *        - factor_edad: baja de a poco desde los 40 años.
 *
 *  3. PESO SUGERIDO = 1RM x intensidad del objetivo, redondeado a lo que existe en un gimnasio
 *     (discos de 2.5 kg, mancuernas de a 1-2 kg).
 */
class RecomendadorCargas
{
    /** Objetivos por Clase (clave = nombre de la Clase normalizado). */
    private const OBJETIVOS = [
        'powerlifting'            => ['etiqueta' => 'Fuerza máxima',          'series' => 5, 'reps' => 5,  'intensidad' => 0.82, 'descanso' => 180],
        'hipertrofia'             => ['etiqueta' => 'Hipertrofia',            'series' => 4, 'reps' => 10, 'intensidad' => 0.72, 'descanso' => 90],
        'tonificacion'            => ['etiqueta' => 'Tonificación',           'series' => 3, 'reps' => 15, 'intensidad' => 0.60, 'descanso' => 60],
        'universal'               => ['etiqueta' => 'Acondicionamiento general', 'series' => 3, 'reps' => 12, 'intensidad' => 0.65, 'descanso' => 75],
        'deportista'              => ['etiqueta' => 'Potencia deportiva',     'series' => 4, 'reps' => 6,  'intensidad' => 0.70, 'descanso' => 120],
        'deportes de combate'     => ['etiqueta' => 'Potencia y resistencia', 'series' => 4, 'reps' => 8,  'intensidad' => 0.68, 'descanso' => 90],
        'entrenamiento funcional' => ['etiqueta' => 'Funcional',              'series' => 3, 'reps' => 12, 'intensidad' => 0.62, 'descanso' => 60],
        'atleta de resistencia'   => ['etiqueta' => 'Resistencia muscular',   'series' => 3, 'reps' => 18, 'intensidad' => 0.50, 'descanso' => 45],
        'adulto mayor'            => ['etiqueta' => 'Fuerza y movilidad segura', 'series' => 2, 'reps' => 12, 'intensidad' => 0.50, 'descanso' => 90],
        'rehabilitacion'          => ['etiqueta' => 'Rehabilitación',         'series' => 2, 'reps' => 15, 'intensidad' => 0.40, 'descanso' => 90],
    ];

    /**
     * Patrones de movimiento: [palabras clave en el nombre, ratio 1RM/peso corporal, tren].
     * El orden importa: se usa el primero que coincide.
     */
    private const PATRONES = [
        ['claves' => ['peso muerto', 'deadlift'],                                  'ratio' => 1.20, 'tren' => 'inferior'],
        ['claves' => ['prensa', 'leg press', 'press de pierna', 'press de piernas'],                                    'ratio' => 1.80, 'tren' => 'inferior'],
        ['claves' => ['hip thrust', 'puente de gluteo', 'glute bridge', 'puente'], 'ratio' => 1.10, 'tren' => 'inferior'],
        ['claves' => ['zancada', 'estocada', 'bulgara', 'lunge', 'step up', 'subida al cajon'], 'ratio' => 0.50, 'tren' => 'inferior'],
        ['claves' => ['sentadilla', 'squat'],                                      'ratio' => 1.00, 'tren' => 'inferior'],
        ['claves' => ['buenos dias', 'good morning'],                              'ratio' => 0.50, 'tren' => 'inferior'],
        ['claves' => ['curl femoral', 'curl de isquio', 'curl de pierna'],         'ratio' => 0.45, 'tren' => 'inferior'],
        ['claves' => ['extension de cuadriceps', 'extension de pierna', 'sillon de cuadriceps'], 'ratio' => 0.60, 'tren' => 'inferior'],
        ['claves' => ['aduccion', 'abduccion'],                                    'ratio' => 0.50, 'tren' => 'inferior'],
        ['claves' => ['gemelo', 'pantorrilla', 'talon', 'calf'],                   'ratio' => 0.90, 'tren' => 'inferior'],
        ['claves' => ['press de banca agarre cerrado', 'press cerrado'],           'ratio' => 0.65, 'tren' => 'superior'],
        ['claves' => ['press frances', 'rompecraneos', 'extension de tricep', 'patada de tricep', 'jalon de tricep', 'tricep'], 'ratio' => 0.28, 'tren' => 'superior'],
        ['claves' => ['curl'],                                                     'ratio' => 0.30, 'tren' => 'superior'],
        ['claves' => ['apertura', 'cruce', 'pec deck', 'contractora', 'fly'],      'ratio' => 0.35, 'tren' => 'superior'],
        ['claves' => ['press militar', 'press de hombro', 'press arnold', 'press por encima', 'overhead'], 'ratio' => 0.50, 'tren' => 'superior'],
        ['claves' => ['face pull'],                                                'ratio' => 0.30, 'tren' => 'superior'],
        ['claves' => ['elevacion lateral', 'elevacion frontal', 'pajaro', 'vuelos', 'posterior'], 'ratio' => 0.15, 'tren' => 'superior'],
        ['claves' => ['press'],                                                    'ratio' => 0.75, 'tren' => 'superior'],
        ['claves' => ['remo', 'row'],                                              'ratio' => 0.65, 'tren' => 'superior'],
        ['claves' => ['jalon', 'pulldown', 'pullover', 'tiron'],                   'ratio' => 0.60, 'tren' => 'superior'],
        ['claves' => ['encogimiento', 'shrug'],                                    'ratio' => 0.80, 'tren' => 'superior'],
        ['claves' => ['muneca', 'antebrazo'],                                      'ratio' => 0.15, 'tren' => 'superior'],
    ];

    /** Ratio de respaldo según la zona del cuerpo (body_part_es) cuando el nombre no coincide. */
    private const RATIO_POR_ZONA = [
        'piernas'     => ['ratio' => 0.60, 'tren' => 'inferior'],
        'pantorrillas'=> ['ratio' => 0.90, 'tren' => 'inferior'],
        'espalda'     => ['ratio' => 0.50, 'tren' => 'superior'],
        'pecho'       => ['ratio' => 0.50, 'tren' => 'superior'],
        'hombros'     => ['ratio' => 0.30, 'tren' => 'superior'],
        'brazos'      => ['ratio' => 0.25, 'tren' => 'superior'],
        'antebrazos'  => ['ratio' => 0.15, 'tren' => 'superior'],
        'abdomen'     => ['ratio' => 0.20, 'tren' => 'superior'],
    ];

    /** Palabras que indican que el ejercicio se hace con el propio cuerpo (sin peso externo). */
    private const SIN_CARGA_CLAVES = [
        'dominada', 'fondos', 'flexion', 'lagartija', 'push up', 'plancha', 'abdominal', 'crunch',
        'mountain', 'escalador', 'burpee', 'russian twist', 'giro ruso', 'ab wheel', 'rueda abdominal',
        'paseo lateral', 'salto', 'jumping', 'sit-up', 'sit up', 'elevacion de piernas', 'bicicleta',
        'superman', 'bird dog', 'dead bug', 'estiramiento', 'movilidad',
    ];

    private const ISOMETRICOS = ['plancha', 'isometric', 'hollow', 'wall sit', 'sentadilla isometrica'];

    private $usuario;
    private $objetivo;
    private $claveObjetivo;
    private $historial = [];

    /**
     * @param object $usuario Modelo Usuario (con la relación clase disponible).
     * @param array  $idsEjercicios IDs para precargar el historial en una sola consulta.
     */
    public function __construct($usuario, array $idsEjercicios = [])
    {
        $this->usuario = $usuario;

        $nombreClase = ($usuario && $usuario->clase) ? $usuario->clase->nombre : 'Universal';
        $clave = self::normalizar($nombreClase);
        $this->claveObjetivo = isset(self::OBJETIVOS[$clave]) ? $clave : 'universal';
        $this->objetivo = self::OBJETIVOS[$this->claveObjetivo];
        $this->objetivo['clase'] = $nombreClase ?: 'Universal';

        if ($usuario && !empty($idsEjercicios)) {
            $this->cargarHistorial((int) $usuario->ID_Usuario, $idsEjercicios);
        }
    }

    /** Resumen del perfil usado para el cálculo (para mostrarle al usuario de dónde sale). */
    public function resumenPerfil(): array
    {
        $u = $this->usuario;
        return [
            'clase'        => $this->objetivo['clase'],
            'objetivo'     => $this->objetivo['etiqueta'],
            'sexo'         => $u ? $u->sexo : null,
            'peso'         => $u ? (float) $u->peso : null,
            'altura_m'     => $u ? $this->alturaMetros() : null,
            'edad'         => $this->edad(),
            'perfil_completo' => $u && (float) $u->peso > 0 && $this->alturaMetros() > 0 && in_array($u->sexo, ['M', 'F'], true),
        ];
    }

    /**
     * Recomendación para un ejercicio.
     * @param object|array $ejercicio Modelo Ejercicio o array con nombre, equipment_es, body_part_es.
     */
    public function recomendar($ejercicio): array
    {
        $ej = is_array($ejercicio) ? $ejercicio : $ejercicio->toArray();
        $id = (int) ($ej['ID_Ejercicio'] ?? 0);
        $nombre = self::normalizar($ej['nombre'] ?? '');
        $equipo = self::normalizar($ej['equipment_es'] ?? '');
        if ($equipo === '') $equipo = $this->equipoDesdeNombre($nombre); // los ejercicios propios no tienen equipment_es
        $zona = self::normalizar($ej['body_part_es'] ?? '');

        $obj = $this->objetivo;
        $base = [
            'series'       => $obj['series'],
            'reps'         => $obj['reps'],
            'unidad'       => 'reps',
            'peso_kg'      => null,
            'descanso_seg' => $obj['descanso'],
            'fuente'       => 'perfil',
            'por_mano'     => $this->esMancuerna($equipo),
            'detalle'      => '',
        ];

        // Cardio: se recomienda tiempo, no carga.
        if ($zona === 'cardio' || $this->contiene($equipo, ['bicicleta fija', 'eliptico', 'escalador', 'skierg'])) {
            $min = in_array($this->claveObjetivo, ['atleta de resistencia', 'deportes de combate'], true) ? 20 : 12;
            return array_merge($base, [
                'series' => 1, 'reps' => $min, 'unidad' => 'min', 'descanso_seg' => 0,
                'detalle' => 'Cardio a ritmo moderado (podés hablar pero con esfuerzo).',
            ]);
        }

        // Isométricos (plancha y similares): se recomiendan segundos.
        if ($this->contiene($nombre, self::ISOMETRICOS)) {
            $seg = (int) round(min(60, max(15, $obj['reps'] * 2.5)) / 5) * 5;
            return array_merge($base, [
                'series' => min(3, $obj['series']), 'reps' => $seg, 'unidad' => 'seg', 'peso_kg' => 0,
                'detalle' => 'Mantené la posición con buena técnica; sumá 5 seg cuando te resulte cómodo.',
            ]);
        }

        // Peso corporal / banda: sin carga externa, se ajustan las repeticiones.
        $sinCarga = $this->contiene($equipo, ['peso corporal', 'banda', 'asistido', 'pelota', 'bosu'])
            || ($equipo === '' && $this->contiene($nombre, self::SIN_CARGA_CLAVES));
        if ($sinCarga) {
            $reps = max(8, min(20, $obj['reps']));
            if ($this->claveObjetivo === 'powerlifting') $reps = 8;
            $detalle = 'Con tu peso corporal. Si llegás fácil a las reps, agregá lastre o hacé la variante más difícil.';
            // Dominadas y fondos levantan todo el cuerpo: pocas reps y opción de asistencia.
            if ($this->contiene($nombre, ['dominada', 'fondos']) && strpos($equipo, 'asistid') === false) {
                $reps = min($reps, 8);
                $detalle = 'Con tu peso corporal. Si no llegás a las reps, usá la máquina asistida o una banda elástica.';
            }
            return array_merge($base, [
                'reps' => $reps, 'peso_kg' => 0,
                'detalle' => $detalle,
            ]);
        }

        // Con historial: se progresa a partir de lo que el usuario ya levantó.
        if ($id && isset($this->historial[$id])) {
            $h = $this->historial[$id];
            $peso = $this->redondear($h['e1rm'] * $obj['intensidad'], $equipo);
            return array_merge($base, [
                'peso_kg' => $peso,
                'fuente'  => 'historial',
                'detalle' => sprintf(
                    'Basado en tu última sesión (%s kg x %d reps, 1RM estimado %s kg) al %d%% para %s.',
                    self::fmt($h['peso']), $h['reps'], self::fmt($h['e1rm']), round($obj['intensidad'] * 100), mb_strtolower($obj['etiqueta'])
                ),
            ]);
        }

        // Sin historial: estimación con el perfil.
        [$ratio, $tren] = $this->ratioEjercicio($nombre, $zona);
        $u = $this->usuario;
        $sexo = $u ? $u->sexo : 'M';
        $fSexo = ($sexo === 'F') ? ($tren === 'inferior' ? 0.75 : 0.55) : 1.0;
        $fEquipo = $this->factorEquipo($equipo);
        $fEdad = $this->factorEdad();
        $pesoRef = $this->pesoReferencia();

        $e1rm = $pesoRef * $ratio * $fEquipo * $fSexo * $fEdad;
        $peso = $this->redondear($e1rm * $obj['intensidad'], $equipo);

        $porMano = $this->esMancuerna($equipo) ? ' por mano' : '';
        return array_merge($base, [
            'peso_kg' => $peso,
            'detalle' => sprintf(
                'Estimado con tu perfil (%s, %s kg, %s) para %s.%s Si las últimas 2 reps no cuestan, subí un poco.',
                $sexo === 'F' ? 'mujer' : 'hombre', self::fmt($u ? (float) $u->peso : $pesoRef),
                $this->edad() ? $this->edad() . ' años' : 'edad sin cargar',
                mb_strtolower($obj['etiqueta']),
                $porMano ? ' Peso' . $porMano . '.' : ''
            ),
        ]);
    }

    // ------------------------------------------------------------------ helpers

    private function cargarHistorial(int $uid, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return;

        $registros = Historial::where('ID_Usuario', $uid)
            ->whereIn('ID_Ejercicio', $ids)
            ->orderBy('fecha', 'desc')
            ->orderBy('ID_Historial', 'desc')
            ->get();

        // Por ejercicio: mejor 1RM estimado dentro de la sesión (fecha) más reciente.
        $fechaUltima = [];
        foreach ($registros as $r) {
            $ejId = (int) $r->ID_Ejercicio;
            $peso = (float) $r->peso;
            $reps = (int) $r->repeticiones;
            if ($peso <= 0 || $reps <= 0) continue;
            if (isset($fechaUltima[$ejId]) && $fechaUltima[$ejId] !== $r->fecha) continue;
            $fechaUltima[$ejId] = $r->fecha;

            $e1rm = $peso * (1 + min($reps, 15) / 30); // Epley (se limita a 15 reps para no inflar)
            if (!isset($this->historial[$ejId]) || $e1rm > $this->historial[$ejId]['e1rm']) {
                $this->historial[$ejId] = ['peso' => $peso, 'reps' => $reps, 'e1rm' => $e1rm];
            }
        }
    }

    private function ratioEjercicio(string $nombre, string $zona): array
    {
        foreach (self::PATRONES as $p) {
            if ($this->contiene($nombre, $p['claves'])) return [$p['ratio'], $p['tren']];
        }
        if (isset(self::RATIO_POR_ZONA[$zona])) {
            return [self::RATIO_POR_ZONA[$zona]['ratio'], self::RATIO_POR_ZONA[$zona]['tren']];
        }
        return [0.30, 'superior'];
    }

    /** Deduce el equipo del nombre ("Press inclinado con mancuernas" -> mancuerna). */
    private function equipoDesdeNombre(string $nombre): string
    {
        $mapa = [
            'mancuerna' => 'mancuerna', 'pesa rusa' => 'pesa rusa', 'kettlebell' => 'pesa rusa',
            'smith' => 'maquina smith', 'polea' => 'polea', 'soga' => 'polea', 'cable' => 'polea',
            'maquina' => 'maquina', 'prensa' => 'maquina', 'banda' => 'banda elastica',
            'barra z' => 'barra z', 'barra' => 'barra',
            // Ejercicios que por definición se hacen con mancuernas aunque el nombre no lo diga
            'arnold' => 'mancuerna', 'martillo' => 'mancuerna', 'elevacion lateral' => 'mancuerna',
            'elevacion frontal' => 'mancuerna',
        ];
        foreach ($mapa as $clave => $equipo) {
            if (strpos($nombre, $clave) !== false) return $equipo;
        }
        return '';
    }

    private function factorEquipo(string $equipo): float
    {
        if ($this->esMancuerna($equipo)) return 0.40;
        if (strpos($equipo, 'smith') !== false) return 0.90;
        if (strpos($equipo, 'polea') !== false || strpos($equipo, 'soga') !== false) return 0.85;
        return 1.0; // barra, máquina, prensa o sin dato
    }

    private function esMancuerna(string $equipo): bool
    {
        return strpos($equipo, 'mancuerna') !== false || strpos($equipo, 'pesa rusa') !== false;
    }

    private function redondear(float $kg, string $equipo): float
    {
        if ($this->esMancuerna($equipo)) {
            $paso = $kg < 10 ? 1.0 : 2.0;
            return max(1.0, round($kg / $paso) * $paso);
        }
        $kg = max(2.5, round($kg / 2.5) * 2.5);
        // Una barra olímpica/hexagonal vacía ya pesa 20 kg; la barra Z unos 10 kg.
        if (strpos($equipo, 'barra z') !== false) return max(10.0, $kg);
        if (strpos($equipo, 'barra') !== false) return max(20.0, $kg);
        return $kg;
    }

    private function alturaMetros(): float
    {
        $alt = $this->usuario ? (float) $this->usuario->altura : 0;
        if ($alt > 3) $alt = $alt / 100; // vino en centímetros
        return $alt;
    }

    private function pesoReferencia(): float
    {
        $u = $this->usuario;
        $peso = $u ? (float) $u->peso : 0;
        if ($peso <= 0) $peso = ($u && $u->sexo === 'F') ? 60 : 72;

        $alt = $this->alturaMetros();
        if ($alt >= 1.2 && $alt <= 2.3) {
            $imc = $peso / ($alt * $alt);
            if ($imc > 25) {
                $ideal = 25 * $alt * $alt;
                $peso = $ideal + 0.4 * ($peso - $ideal);
            }
        }
        return $peso;
    }

    private function edad(): ?int
    {
        $fn = $this->usuario ? $this->usuario->fecha_nacimiento : null;
        if (!$fn || $fn === '0000-00-00') return null;
        try {
            return (new \DateTime($fn))->diff(new \DateTime())->y;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function factorEdad(): float
    {
        $e = $this->edad();
        if ($e === null) return 1.0;
        if ($e < 16) return 0.70;
        if ($e < 18) return 0.85;
        if ($e < 40) return 1.0;
        if ($e < 50) return 0.92;
        if ($e < 60) return 0.82;
        if ($e < 70) return 0.70;
        return 0.60;
    }

    private function contiene(string $texto, array $claves): bool
    {
        foreach ($claves as $c) {
            if ($c !== '' && strpos($texto, $c) !== false) return true;
        }
        return false;
    }

    private static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }

    /** Minúsculas y sin tildes (para comparar nombres sin importar acentos). */
    public static function normalizar(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s), 'UTF-8');
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }
}

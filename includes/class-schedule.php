<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WPCB_Schedule
 * Maneja la lógica de horarios de oficina con zona horaria configurable.
 */
class WPCB_Schedule {

    /** Días de la semana en español */
    public static function day_labels(): array {
        return [
            'monday'    => 'Lunes',
            'tuesday'   => 'Martes',
            'wednesday' => 'Miércoles',
            'thursday'  => 'Jueves',
            'friday'    => 'Viernes',
            'saturday'  => 'Sábado',
            'sunday'    => 'Domingo',
        ];
    }

    /** Devuelve las opciones guardadas */
    public static function get_options(): array {
        $defaults = [
            'timezone'      => 'America/La_Paz',
            'office_hours'  => [
                'monday'    => [ 'enabled' => true,  'open' => '09:00', 'close' => '18:00' ],
                'tuesday'   => [ 'enabled' => true,  'open' => '09:00', 'close' => '18:00' ],
                'wednesday' => [ 'enabled' => true,  'open' => '09:00', 'close' => '18:00' ],
                'thursday'  => [ 'enabled' => true,  'open' => '09:00', 'close' => '18:00' ],
                'friday'    => [ 'enabled' => true,  'open' => '09:00', 'close' => '18:00' ],
                'saturday'  => [ 'enabled' => false, 'open' => '09:00', 'close' => '13:00' ],
                'sunday'    => [ 'enabled' => false, 'open' => '09:00', 'close' => '12:00' ],
            ],
            'holidays'      => [],   // array de fechas 'YYYY-MM-DD'
            'away_message'  => 'Hola 👋 Estamos fuera de horario. Nuestro horario es de lunes a viernes de 9:00 a 18:00. ¿En qué te puedo ayudar mientras tanto?',
            'welcome_msg'   => '¡Hola! 👋 Bienvenido/a. ¿En qué te podemos ayudar hoy?',
            'bot_enabled'   => true,
            'bot_name'      => 'Asistente Virtual',
            'bot_avatar'    => '💬',
            'company_info'  => 'Somos una empresa comprometida con el mejor servicio.',
        ];

        $saved = get_option( 'wpcb_schedule', [] );
        return wp_parse_args( $saved, $defaults );
    }

    /**
     * ¿Estamos dentro del horario de oficina ahora mismo?
     */
    public static function is_office_open(): bool {
        $opts = self::get_options();

        // Crear objeto DateTime en la zona horaria configurada
        try {
            $tz  = new DateTimeZone( $opts['timezone'] );
            $now = new DateTime( 'now', $tz );
        } catch ( Exception $e ) {
            $tz  = new DateTimeZone( 'America/La_Paz' );
            $now = new DateTime( 'now', $tz );
        }

        // Verificar si hoy es festivo
        $today_date = $now->format( 'Y-m-d' );
        $holidays   = $opts['holidays'] ?? [];
        if ( in_array( $today_date, $holidays, true ) ) {
            return false;
        }

        // Nombre del día en inglés (lowercase)
        $day_name = strtolower( $now->format( 'l' ) ); // 'monday', 'tuesday', etc.
        $schedule = $opts['office_hours'][ $day_name ] ?? null;

        if ( ! $schedule || empty( $schedule['enabled'] ) ) {
            return false;
        }

        // Comparar hora actual con rango
        $current_time = $now->format( 'H:i' );
        return ( $current_time >= $schedule['open'] && $current_time < $schedule['close'] );
    }

    /**
     * Devuelve info del horario actual (para el cliente)
     */
    public static function get_status_info(): array {
        $opts    = self::get_options();
        $is_open = self::is_office_open();

        try {
            $tz  = new DateTimeZone( $opts['timezone'] );
            $now = new DateTime( 'now', $tz );
        } catch ( Exception $e ) {
            $tz  = new DateTimeZone( 'America/La_Paz' );
            $now = new DateTime( 'now', $tz );
        }

        // Próximo horario de apertura
        $next_open = self::get_next_open_time( $now, $opts );

        return [
            'is_open'      => $is_open,
            'bot_enabled'  => (bool) $opts['bot_enabled'],
            'bot_name'     => $opts['bot_name'],
            'away_message' => $opts['away_message'],
            'welcome_msg'  => $opts['welcome_msg']  ?? '¡Hola! 👋 ¿En qué te ayudamos?',
            'bot_avatar'   => $opts['bot_avatar']   ?? '💬',
            'timezone'     => $opts['timezone'],
            'current_time' => $now->format( 'Y-m-d H:i:s' ),
            'next_open'    => $next_open,
        ];
    }

    /** Calcula cuándo vuelve a abrir la oficina */
    private static function get_next_open_time( DateTime $now, array $opts ): string {
        $hours  = $opts['office_hours'];
        $days   = array_keys( self::day_labels() );
        $cloned = clone $now;

        for ( $i = 0; $i <= 7; $i++ ) {
            if ( $i > 0 ) {
                $cloned->modify( '+1 day' );
                $cloned->setTime( 0, 0 );
            }
            $day_name = strtolower( $cloned->format( 'l' ) );
            $schedule = $hours[ $day_name ] ?? null;
            if ( ! $schedule || empty( $schedule['enabled'] ) ) continue;

            $date_str    = $cloned->format( 'Y-m-d' );
            $holidays    = $opts['holidays'] ?? [];
            if ( in_array( $date_str, $holidays, true ) ) continue;

            $open_time = $date_str . ' ' . $schedule['open'];
            if ( $open_time > $now->format( 'Y-m-d H:i' ) ) {
                return $open_time;
            }
        }

        return '';
    }
}

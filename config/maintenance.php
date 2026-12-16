<?php

/**
 * Configuration de la maintenance de l'application
 * Sauvegarde et nettoyage périodique
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Périodes de rétention des données (en jours)
    |--------------------------------------------------------------------------
    */
    'retention' => [
        // Logs et audit
        'activity_logs' => env('RETENTION_ACTIVITY_LOGS', 365),
        'login_attempts' => env('RETENTION_LOGIN_ATTEMPTS', 90),
        'user_sessions' => env('RETENTION_USER_SESSIONS', 30),
        'security_alerts_resolved' => env('RETENTION_SECURITY_ALERTS', 365),

        // Transactions (ne pas supprimer, archiver)
        'archive_transactions_after' => env('ARCHIVE_TRANSACTIONS_AFTER', 1825), // 5 ans
    ],

    /*
    |--------------------------------------------------------------------------
    | Configuration des sauvegardes
    |--------------------------------------------------------------------------
    */
    'backup' => [
        // Chemin de stockage des sauvegardes
        'path' => env('BACKUP_PATH', storage_path('backups')),

        // Second dossier où recopier chaque sauvegarde (autre disque, clé USB,
        // dossier synchronisé dans le cloud…). Sans lui, une panne du disque du
        // serveur emporte la base ET toutes ses sauvegardes.
        'copy_to' => env('BACKUP_COPY_PATH', ''),

        // Nombre de jours de sauvegardes à conserver (la plus récente est toujours gardée)
        'keep_days' => env('BACKUP_KEEP_DAYS', 14),

        // Compresser les sauvegardes
        'compress' => env('BACKUP_COMPRESS', true),

        // Inclure les fichiers uploadés
        'include_uploads' => env('BACKUP_INCLUDE_UPLOADS', true),

        // Chemins de mysqldump et mysql (vide : cherchés dans le PATH du serveur)
        'mysqldump_path' => env('MYSQLDUMP_PATH', ''),
        'mysql_path' => env('MYSQL_PATH', ''),

        // Copie hors serveur dans un bucket Backblaze B2 (clé limitée à ce bucket, sans droit de suppression)
        'b2' => [
            'key_id'          => env('B2_KEY_ID', ''),
            'application_key' => env('B2_APPLICATION_KEY', ''),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */
    'notifications' => [
        // Activer les notifications par email
        'enabled' => env('MAINTENANCE_NOTIFICATIONS', true),

        // Email de notification
        'email' => env('MAINTENANCE_NOTIFICATION_EMAIL', null),

        // Notifier en cas de succès
        'notify_on_success' => env('MAINTENANCE_NOTIFY_SUCCESS', false),

        // Notifier en cas d'échec
        'notify_on_failure' => env('MAINTENANCE_NOTIFY_FAILURE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Planification automatique
    |--------------------------------------------------------------------------
    */
    'schedule' => [
        // Sauvegarde quotidienne
        'backup_daily' => env('SCHEDULE_BACKUP_DAILY', true),
        'backup_time' => env('SCHEDULE_BACKUP_TIME', '02:00'),

        // Nettoyage hebdomadaire
        'cleanup_weekly' => env('SCHEDULE_CLEANUP_WEEKLY', true),
        'cleanup_day' => env('SCHEDULE_CLEANUP_DAY', 'sunday'),
        'cleanup_time' => env('SCHEDULE_CLEANUP_TIME', '03:00'),
    ],

];

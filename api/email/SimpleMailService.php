<?php
/**
 * Simple Mail Service
 * Uses PHP native mail() function with our Email Notification helpers
 * License Management System - cPanel Compatible
 */

require_once __DIR__ . '/../utils/EmailNotifications.php';
require_once __DIR__ . '/../config/database.php';

class SimpleMailService {
    
    private $pdo;
    private $adminEmail = 'accounts@cybaemtech.net';
    
    public function __construct() {
        try {
            // Get database connection from shared config
            $database = new Database();
            $this->pdo = $database->getConnection();
        } catch (Exception $e) {
            error_log("SimpleMailService DB Connection Error: " . $e->getMessage());
            throw $e;
        }
    }
    
    /**
     * Send daily license expiration notifications
     * Called by cron job
     */
    public function sendDailyNotifications() {
        $sent = 0;
        $failed = 0;
        $details = [];
        
        try {
            // Get notification settings
            $stmt = $this->pdo->prepare("SELECT * FROM notification_settings WHERE user_id = 1 LIMIT 1");
            $stmt->execute();
            $settings = $stmt->fetch();
            
            if (!$settings || !$settings['email_notifications_enabled']) {
                return [
                    'sent' => 0,
                    'failed' => 0,
                    'total' => 0,
                    'details' => ['Notifications disabled']
                ];
            }
            
            // Get licenses expiring within configured days
            $daysBeforeExpiry = intval($settings['days_before_expiry'] ?? 30);
            
            // Get expiring licenses with client and vendor details
            $query = "
                SELECT 
                    l.*,
                    c.name as client_name,
                    c.email as client_email,
                    v.company_name as vendor_name
                FROM licenses l
                LEFT JOIN clients c ON l.client_id = c.id
                LEFT JOIN vendors v ON l.vendor_id = v.id
                WHERE l.expiry_date IS NOT NULL
                AND l.expiry_date >= CURDATE()
                AND l.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
                ORDER BY l.expiry_date ASC
            ";
            
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$daysBeforeExpiry]);
            $licenses = $stmt->fetchAll();
            
            foreach ($licenses as $license) {
                try {
                    if (empty($license['client_email'])) {
                        $failed++;
                        $details[] = "No email for license: " . ($license['tool_name'] ?? 'Unknown');
                        continue;
                    }
                    
                    // Calculate days until expiry
                    $expiryDate = new DateTime($license['expiry_date']);
                    $today = new DateTime();
                    $daysUntilExpiry = $today->diff($expiryDate)->days;
                    
                    // Check if already expired
                    if ($expiryDate < $today) {
                        $daysUntilExpiry = 0;
                    }
                    
                    // Send email using our PHP email helper
                    $result = sendLicenseExpirationNotification(
                        $license,
                        $daysUntilExpiry,
                        $license['client_email'],
                        $this->adminEmail
                    );
                    
                    if ($result) {
                        $sent++;
                        $details[] = "✅ Sent to {$license['client_email']} for {$license['tool_name']}";
                        
                        // Log the sent email
                        $this->logEmail($license['id'], $license['client_email'], $daysUntilExpiry);
                    } else {
                        $failed++;
                        $details[] = "❌ Failed to send to {$license['client_email']}";
                    }
                    
                } catch (Exception $e) {
                    $failed++;
                    $details[] = "❌ Error for {$license['tool_name']}: " . $e->getMessage();
                    error_log("Email send error: " . $e->getMessage());
                }
            }
            
        } catch (Exception $e) {
            error_log("SendDailyNotifications Error: " . $e->getMessage());
            throw $e;
        }
        
        return [
            'sent' => $sent,
            'failed' => $failed,
            'total' => $sent + $failed,
            'details' => $details
        ];
    }
    
    /**
     * Send manual notification for specific license
     */
    public function sendManualNotification($licenseId) {
        try {
            // Get license with client and vendor details
            $query = "
                SELECT 
                    l.*,
                    c.name as client_name,
                    c.email as client_email,
                    v.company_name as vendor_name
                FROM licenses l
                LEFT JOIN clients c ON l.client_id = c.id
                LEFT JOIN vendors v ON l.vendor_id = v.id
                WHERE l.id = ?
            ";
            
            $stmt = $this->pdo->prepare($query);
            $stmt->execute([$licenseId]);
            $license = $stmt->fetch();
            
            if (!$license) {
                return [
                    'success' => false,
                    'error' => 'License not found'
                ];
            }
            
            if (empty($license['client_email'])) {
                return [
                    'success' => false,
                    'error' => 'No email address for this client'
                ];
            }
            
            // Calculate days until expiry
            if (!$license['expiry_date']) {
                return [
                    'success' => false,
                    'error' => 'No expiry date set for this license'
                ];
            }
            
            $expiryDate = new DateTime($license['expiry_date']);
            $today = new DateTime();
            $daysUntilExpiry = $today->diff($expiryDate)->days;
            
            // Check if already expired
            if ($expiryDate < $today) {
                $daysUntilExpiry = 0;
            }
            
            // Send email
            $result = sendLicenseExpirationNotification(
                $license,
                $daysUntilExpiry,
                $license['client_email'],
                $this->adminEmail
            );
            
            if ($result) {
                // Log the email
                $this->logEmail($license['id'], $license['client_email'], $daysUntilExpiry);
                
                return [
                    'success' => true,
                    'message' => 'Email sent successfully',
                    'sent_to' => $license['client_email']
                ];
            } else {
                return [
                    'success' => false,
                    'error' => 'Failed to send email'
                ];
            }
            
        } catch (Exception $e) {
            error_log("SendManualNotification Error: " . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Send test email
     */
    public function sendTestEmail($to, $subject = "Test Email from LicenseHub", $message = "This is a test email to verify email functionality.") {
        try {
            $result = sendTestEmail($to, $subject, $message);
            
            return [
                'success' => $result,
                'message' => $result ? 'Test email sent successfully' : 'Failed to send test email',
                'sent_to' => $to
            ];
        } catch (Exception $e) {
            error_log("SendTestEmail Error: " . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Log sent email to database
     */
    private function logEmail($licenseId, $recipientEmail, $daysUntilExpiry) {
        try {
            // Create email_notifications table if it doesn't exist
            $createTable = "
                CREATE TABLE IF NOT EXISTS email_notifications (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    license_id INT NOT NULL,
                    recipient_email VARCHAR(255) NOT NULL,
                    days_until_expiry INT NOT NULL,
                    sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_license (license_id),
                    INDEX idx_sent_at (sent_at)
                )
            ";
            $this->pdo->exec($createTable);
            
            // Insert log entry
            $stmt = $this->pdo->prepare("
                INSERT INTO email_notifications 
                (license_id, recipient_email, days_until_expiry) 
                VALUES (?, ?, ?)
            ");
            $stmt->execute([$licenseId, $recipientEmail, $daysUntilExpiry]);
            
        } catch (Exception $e) {
            // Log error but don't throw - logging failure shouldn't break email sending
            error_log("Email log error: " . $e->getMessage());
        }
    }
}

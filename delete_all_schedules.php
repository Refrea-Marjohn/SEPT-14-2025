<?php
require_once 'config.php';

try {
    // Delete all schedules
    $stmt = $conn->prepare("DELETE FROM case_schedules");
    $stmt->execute();
    
    $deleted_count = $stmt->affected_rows;
    
    echo "<h2>✅ Schedule Deletion Complete!</h2>";
    echo "<p><strong>Deleted:</strong> $deleted_count schedules</p>";
    echo "<p><strong>Status:</strong> All schedules have been removed from the database</p>";
    echo "<hr>";
    echo "<h3>🧪 Ready for Testing!</h3>";
    echo "<p>Now you can test the 'Created By' feature by:</p>";
    echo "<ol>";
    echo "<li>Creating new schedules as different users (Admin, Employee, Attorney)</li>";
    echo "<li>Checking the 'View Details' modal to see if 'Created By' shows correctly</li>";
    echo "<li>Verifying the feature works across all schedule pages</li>";
    echo "</ol>";
    echo "<hr>";
    echo "<p><a href='admin_schedule.php'>Go to Admin Schedule</a> | ";
    echo "<a href='employee_schedule.php'>Go to Employee Schedule</a> | ";
    echo "<a href='attorney_schedule.php'>Go to Attorney Schedule</a></p>";
    
} catch (Exception $e) {
    echo "<h2>❌ Error</h2>";
    echo "<p>Error deleting schedules: " . $e->getMessage() . "</p>";
}
?>

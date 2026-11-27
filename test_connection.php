<?php
// Test database connection
include_once 'config/database.php';

echo "<h2>MTU-SIMS Database Connection Test</h2>";

try {
    // Test connection
    if ($db->conn->connect_error) {
        echo "<p style='color: red;'>❌ Connection failed: " . $db->conn->connect_error . "</p>";
    } else {
        echo "<p style='color: green;'>✅ Database connection successful!</p>";
        
        // Test database exists
        $tables = $db->all("SHOW TABLES");
        if (count($tables) > 0) {
            echo "<p style='color: green;'>✅ Database 'mtu_sims' exists with " . count($tables) . " tables:</p>";
            echo "<ul>";
            foreach ($tables as $row) {
                echo "<li>" . htmlspecialchars((string) array_values($row)[0]) . "</li>";
            }
            echo "</ul>";
            
            // Test sample data
            $deptCount = (int) $db->value("SELECT COUNT(*) AS count FROM departments", [], 0);
            echo "<p style='color: green;'>✅ Found " . $deptCount . " departments in database</p>";
            
            $bookCount = (int) $db->value("SELECT COUNT(*) AS count FROM library_books", [], 0);
            echo "<p style='color: green;'>✅ Found " . $bookCount . " books in database</p>";
            
        } else {
            echo "<p style='color: orange;'>⚠️ Database exists but no tables found. Run <a href='install.php'>install.php</a> to create the schema.</p>";
        }
    }
} catch (Exception $e) {
    echo "<p style='color: red;'>❌ Error: " . $e->getMessage() . "</p>";
}

echo "<hr>";
echo "<h3>Next Steps:</h3>";
echo "<ol>";
echo "<li>If connection failed: Start XAMPP MySQL service</li>";
echo "<li>If no tables: run <a href='install.php'>install.php</a></li>";
echo "<li>If successful: <a href='index.html'>Open the MTU-SIMS site</a></li>";
echo "</ol>";

$db->close();
?>

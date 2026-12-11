<?php
include 'db.php';

$sql = "SELECT * FROM categories";
$result = $conn->query($sql);
?>

<h2>Shop By Category</h2>

<?php while ($row = $result->fetch_assoc()) { ?>

    <a href="category.php?id=<?php echo $row['id']; ?>">
        <?php echo htmlspecialchars($row['name']); ?>
    </a>

    <br><br>

<?php } ?>

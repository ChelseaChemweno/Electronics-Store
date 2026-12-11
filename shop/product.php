<?php
include 'db.php';

$id = $_GET['id'] ?? 0;

$stmt = $conn->prepare("SELECT * FROM products WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();

$result = $stmt->get_result();
$product = $result->fetch_assoc();

if (!$product) {
    die("Product not found.");
}

$colorStmt = $conn->prepare(
    "SELECT * FROM product_colors WHERE product_id = ?"
);

$colorStmt->bind_param("i", $id);
$colorStmt->execute();

$colors = $colorStmt->get_result();
?>

<h2><?php echo htmlspecialchars($product['name']); ?></h2>

<img src="<?php echo htmlspecialchars($product['image']); ?>"
     width="250">

<p><?php echo htmlspecialchars($product['description']); ?></p>

<h3>
    KSh <?php echo number_format($product['price'], 2); ?>
</h3>

<?php if ($product['sale_price'] !== null) { ?>
    <p>
        Sale Price: KSh
        <?php echo number_format($product['sale_price'], 2); ?>
    </p>
<?php } ?>

<p>Available Stock: <?php echo $product['stock']; ?></p>

<h3>Available Colours</h3>

<?php while ($color = $colors->fetch_assoc()) { ?>

    <span style="
        display:inline-block;
        width:25px;
        height:25px;
        border-radius:50%;
        background:<?php echo htmlspecialchars($color['color_hex']); ?>;
        border:1px solid #ccc;
        margin:5px;
    " title="<?php echo htmlspecialchars($color['color_name']); ?>">
    </span>

<?php } ?>
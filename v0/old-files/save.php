<?php 

$getSentence = $_GET['sentence'];
$getOcorrencies = $_GET['ocorrencies'];
$familySentence = substr_count($getSentence, " ") + 1;

require_once __DIR__ . '/../model/conn.php';
$conn = createDatabaseConnection();

$sql = "INSERT INTO snapshot (structure, ocorrencies, family)
VALUES (\"$getSentence\", $getOcorrencies, $familySentence)";

if ($conn->query($sql) === TRUE) {
  echo "New record created successfully";
} else {
  echo "Error: " . $sql . "<br>" . $conn->error;
}

$conn->close();

?>
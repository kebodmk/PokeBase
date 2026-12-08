<?PHP

function url(){
    $baseFilePath="/translator_coordinator/web";
    if(isset($_SERVER['HTTPS'])){
        $protocol = ($_SERVER['HTTPS'] && $_SERVER['HTTPS'] != "off") ? "https" : "http";
    }
    else{
        $protocol = 'http';
    }
    return $protocol . "://" . $_SERVER['HTTP_HOST'] .  $baseFilePath;
}
function getJSONFromURL($url){
    // Fetch the JSON string from the URL
    $json_data = file_get_contents($url);

    // Check if the request was successful
    if ($json_data === FALSE) {
        die("Error: Unable to fetch pokemon card data from the API.");
    }

    // Decode the JSON string into an associative PHP array
    $response = json_decode($json_data, true);

    // Verify JSON decoding was successful
    if (json_last_error() !== JSON_ERROR_NONE) {
        die("Error decoding JSON: " . json_last_error_msg());
    }
    return $response;
}

//For server since Hostinger wants to annoy me
// Returns a file's path with its last-modified time appended, so a changed file is never served from cache
function asset(string $path): string
{
    $file = dirname(__DIR__) . "/" . ltrim($path, "/");
    $version = is_file($file) ? filemtime($file) : 0;

    return $path . "?v=" . $version;
}

// Prev / page numbers / Next links, same markup as the sales and search pagers.
// Links keep the current query string and only change ?page=. Empty when there is one page.
function pagination(int $page, int $totalPages, string $anchor = ""): string
{
    if ($totalPages <= 1) {
        return "";
    }

    $link = function ($label, int $target, bool $disabled = false, bool $current = false) use ($anchor) {
        if ($disabled) {
            return "<span class='page-btn disabled'>$label</span>";
        }
        $href = htmlspecialchars("?" . http_build_query(array_merge($_GET, ["page" => $target])) . $anchor, ENT_QUOTES);
        return "<a class='page-btn" . ($current ? " current" : "") . "' href='$href'"
            . ($current ? " aria-current='page'" : "") . ">$label</a>";
    };

    $pager = $link("&laquo; Prev", $page - 1, $page <= 1);

    // First, last, and two either side of the current page, with … for the gaps
    $last = 0;
    for ($i = 1; $i <= $totalPages; $i++) {
        if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
            if ($last && $i - $last > 1) {
                $pager .= "<span class='page-gap'>&hellip;</span>";
            }
            $pager .= $link($i, $i, false, $i === $page);
            $last = $i;
        }
    }

    return $pager . $link("Next &raquo;", $page + 1, $page >= $totalPages);
}

?>
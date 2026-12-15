<?php

declare(strict_types=1);

// Dispute screenshots: loaded by run.php, PHP 7.4 compatible.

use Datamoll\Provider\DatamollApiException;
use Datamoll\Provider\DatamollDisputeEvidence;
use Datamoll\Provider\DatamollDisputeEvidenceFile;
use Datamoll\Provider\DatamollDisputeForwardResult;
use Datamoll\Provider\DatamollProviderClient;
use Datamoll\Provider\Tests\MockTransport;
use Datamoll\Provider\Transport\TransportResponse;

const EVIDENCE_PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR";
const EVIDENCE_JPEG = "\xff\xd8\xff\xe0\0\x10JFIF";
const EVIDENCE_WEBP = "RIFF\x10\0\0\0WEBPVP8 ";

function evidenceClient(MockTransport $transport): DatamollProviderClient
{
    return DatamollProviderClient::fromArray(["providerKey" => "key:secret", "baseUrl" => "https://example.test/api/v1/provider", "transport" => $transport]);
}

function pictureResponse(string $contentType, string $bytes, array $headers = []): TransportResponse
{
    return new TransportResponse(200, ["content-type" => $contentType] + $headers, $bytes);
}

test("DatamollDisputeEvidence::fromBytes reads the type from the file itself", function (): void {
    assertSame(["content_type" => "image/png", "data" => base64_encode(EVIDENCE_PNG)], DatamollDisputeEvidence::fromBytes(EVIDENCE_PNG));
    assertSame("image/jpeg", DatamollDisputeEvidence::fromBytes(EVIDENCE_JPEG)["content_type"]);
    assertSame("image/webp", DatamollDisputeEvidence::fromBytes(EVIDENCE_WEBP)["content_type"]);
    assertSame(3, DatamollDisputeEvidence::MAX_SCREENSHOTS);
    assertSame(2097152, DatamollDisputeEvidence::MAX_BYTES);

    assertThrows(fn () => DatamollDisputeEvidence::fromBytes(""), InvalidArgumentException::class, "Screenshot is empty.");
    assertThrows(fn () => DatamollDisputeEvidence::fromBytes("GIF89a......"), InvalidArgumentException::class, "is not a PNG, JPEG or WebP picture");
    assertThrows(fn () => DatamollDisputeEvidence::fromBytes("<svg xmlns=\"http://www.w3.org/2000/svg\"/>"), InvalidArgumentException::class, "is not a PNG");
    // Exactly 2 MiB is accepted, one byte more is not.
    $limit = EVIDENCE_PNG . str_repeat("\0", DatamollDisputeEvidence::MAX_BYTES - strlen(EVIDENCE_PNG));
    assertSame("image/png", DatamollDisputeEvidence::fromBytes($limit)["content_type"]);
    assertThrows(fn () => DatamollDisputeEvidence::fromBytes($limit . "\0"), InvalidArgumentException::class, "larger than 2 MiB");
});

test("createDispute sends screenshots and refuses bad ones before any request", function (): void {
    $transport = new MockTransport([jsonResponse(disputePayload(55), 201)]);
    $client = evidenceClient($transport);
    $evidence = [DatamollDisputeEvidence::fromBytes(EVIDENCE_PNG), DatamollDisputeEvidence::fromBytes(EVIDENCE_JPEG)];

    $client->createDispute([
        "external_order_id" => "partner-order-1",
        "reason" => "Invalid credentials",
        "items" => ["login:password"],
        "evidence" => $evidence,
    ]);
    $body = json_decode($transport->requests[0]->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    assertSame($evidence, $body["evidence"]);
    assertSame("application/json", $transport->requests[0]->headers["Accept"]);

    $base = ["external_order_id" => "partner-order-1", "reason" => "Invalid credentials"];
    $png = DatamollDisputeEvidence::fromBytes(EVIDENCE_PNG);
    $bad = [
        "not a list" => [$png, "must be a list of screenshots"],
        "keyed" => [["a" => $png], "must be a list of screenshots"],
        "four" => [[$png, $png, $png, $png], "at most 3 screenshots"],
        "extra key" => [[$png + ["name" => "a.png"]], "evidence[1] must hold exactly content_type and data"],
        "short type" => [[["content_type" => "png", "data" => $png["data"]]], "evidence[1].content_type"],
        "data url" => [[["content_type" => "image/png", "data" => "data:image/png;base64," . $png["data"]]], "standard base64"],
        "line break" => [[["content_type" => "image/png", "data" => chunk_split(base64_encode(EVIDENCE_PNG . str_repeat("x", 80)), 76)]], "standard base64"],
        "no padding" => [[["content_type" => "image/png", "data" => rtrim($png["data"], "=")]], "standard base64"],
        "empty" => [[["content_type" => "image/png", "data" => ""]], "evidence[1] is empty"],
        "not a picture" => [[$png, ["content_type" => "image/png", "data" => base64_encode("GIF89a......")]], "evidence[2] is not a PNG"],
        "too big" => [[["content_type" => "image/png", "data" => base64_encode(EVIDENCE_PNG . str_repeat("\0", DatamollDisputeEvidence::MAX_BYTES))]], "evidence[1] is larger than 2 MiB"],
    ];
    $quiet = new MockTransport([]);
    foreach ($bad as $label => [$value, $message]) {
        $error = assertThrows(
            fn () => evidenceClient($quiet)->createDispute($base + ["evidence" => $value]),
            InvalidArgumentException::class,
            $message
        );
        assertTrue(strpos($error->getMessage(), "Invalid Datamoll dispute payload: ") === 0, $label);
    }
    assertCountSame(0, $quiet->requests);

    // A client that builds its own entries with any picture type label still works.
    $own = new MockTransport([jsonResponse(disputePayload(56), 201)]);
    evidenceClient($own)->createDispute($base + ["evidence" => [["data" => $png["data"], "content_type" => "image/x-png"]]]);
    assertCountSame(1, $own->requests);
});

test("getDisputeEvidence and getDisputeReplyEvidence download a checked picture", function (): void {
    $transport = new MockTransport([
        pictureResponse("image/png", EVIDENCE_PNG, ["x-request-id" => "req_pic", "ratelimit-remaining" => "59"]),
        pictureResponse("image/webp; charset=binary", EVIDENCE_WEBP),
    ]);
    $client = evidenceClient($transport);

    $own = $client->getDisputeEvidence(55, 1);
    assertTrue($own->data instanceof DatamollDisputeEvidenceFile);
    assertSame("image/png", $own->data->contentType);
    assertSame(EVIDENCE_PNG, $own->data->content);
    assertSame("req_pic", $own->requestId);
    assertSame("59", $own->rateLimit->remaining);
    $reply = $client->getDisputeReplyEvidence(55, 3);
    assertSame("image/webp", $reply->data->contentType);

    [$first, $second] = $transport->requests;
    assertSame("GET https://example.test/api/v1/provider/disputes/55/evidence/1", $first->method . " " . $first->url);
    assertSame("https://example.test/api/v1/provider/disputes/55/reply-evidence/3", $second->url);
    assertSame("image/png, image/jpeg, image/webp, application/json", $first->headers["Accept"]);
    assertTrue($first->body === null);

    foreach ([[0, 1, "disputeId"], [55, 0, "position"], [55, 4, "position must be 1, 2 or 3"]] as [$id, $position, $message]) {
        assertThrows(fn () => evidenceClient(new MockTransport([]))->getDisputeEvidence($id, $position), InvalidArgumentException::class, $message);
    }
});

test("a screenshot answer that is not the picture it claims is refused", function (): void {
    $cases = [
        "html" => pictureResponse("text/html", "<script>alert(1)</script>"),
        "svg" => pictureResponse("image/svg+xml", "<svg/>"),
        "type mismatch" => pictureResponse("image/jpeg", EVIDENCE_PNG),
        "json" => jsonResponse(["ok" => true]),
        "no type" => new TransportResponse(200, [], EVIDENCE_PNG),
    ];
    foreach ($cases as $label => $response) {
        $error = assertThrows(
            fn () => evidenceClient(new MockTransport([$response]))->getDisputeEvidence(55, 1),
            DatamollApiException::class,
            "must be a PNG, JPEG or WebP picture"
        );
        assertSame("invalid_response", $error->apiCode, $label);
    }

    $missing = assertThrows(
        fn () => evidenceClient(new MockTransport([
            jsonResponse(["error" => ["code" => "evidence_not_found", "message" => "Screenshot not found"]], 404),
        ]))->getDisputeEvidence(55, 2),
        DatamollApiException::class
    );
    assertSame("evidence_not_found", $missing->apiCode);
    assertSame(404, $missing->statusCode);
});

test("forwardDispute sends its screenshots with every dispute it opens", function (): void {
    $transport = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A, LINE_B])),
        jsonResponse(disputeFor(601, [LINE_A, LINE_B]), 201),
    ]);
    $evidence = [DatamollDisputeEvidence::fromBytes(EVIDENCE_JPEG)];

    $result = forwardClient($transport)->forwardDispute([
        "ticket_id" => "ticket-12",
        "external_order_id" => "shop-70",
        "reason" => "Buyer cannot log in",
        "lines" => [LINE_A, LINE_B],
        "evidence" => $evidence,
    ]);

    assertSame(DatamollDisputeForwardResult::OPENED, $result->outcome);
    $body = json_decode($transport->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    assertSame($evidence, $body["evidence"]);
    assertSame(["order_id", "external_dispute_id", "reason", "items", "evidence"], array_keys($body));
    assertSame(ownDisputeId("ticket-12", [LINE_A, LINE_B]), $body["external_dispute_id"], "screenshots do not change the dispute id");

    // Without evidence (or with an empty list) the body stays as before.
    $plain = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A])),
        jsonResponse(disputeFor(602, [LINE_A]), 201),
    ]);
    forwardClient($plain)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A], "evidence" => []]);
    $plainBody = json_decode($plain->requests[1]->body ?? "", true, 512, JSON_THROW_ON_ERROR);
    assertTrue(!array_key_exists("evidence", $plainBody));

    $quiet = new MockTransport([]);
    assertThrows(
        fn () => forwardClient($quiet)->forwardDispute(["ticket_id" => "t", "external_order_id" => "shop-70", "reason" => "x", "lines" => [LINE_A], "evidence" => ["data" => "x"]]),
        InvalidArgumentException::class,
        "evidence must be a list"
    );
    assertCountSame(0, $quiet->requests);
});

test("forwardDispute passes evidence_unavailable on to the caller", function (): void {
    $transport = new MockTransport([
        jsonResponse(deliveredOrder([LINE_A])),
        jsonResponse(["error" => ["code" => "evidence_unavailable", "message" => "Screenshots are not accepted now"]], 409),
    ]);

    $error = assertThrows(
        fn () => forwardClient($transport)->forwardDispute([
            "ticket_id" => "t",
            "external_order_id" => "shop-70",
            "reason" => "x",
            "lines" => [LINE_A],
            "evidence" => [DatamollDisputeEvidence::fromBytes(EVIDENCE_PNG)],
        ]),
        DatamollApiException::class
    );
    assertSame("evidence_unavailable", $error->apiCode);
    assertCountSame(2, $transport->requests);
});

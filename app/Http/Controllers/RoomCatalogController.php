<?php

namespace App\Http\Controllers;

use App\Services\CurrentAdministrativeAccess;
use App\Services\RoomCatalogService;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RoomCatalogController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeCatalog($request);
        $state = $request->query('state', 'active');
        abort_unless(is_string($state) && in_array($state, ['active', 'retired'], true), 422);
        $query = DB::table('resources')->where('kind', 'room');
        $state === 'active' ? $query->whereNull('retired_at') : $query->whereNotNull('retired_at');

        $cursor = null;
        if (($encoded = $request->query('cursor')) !== null) {
            abort_unless(is_string($encoded) && strlen($encoded) <= 512, 422);
            $decoded = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true) ?: '', true);
            abort_unless(is_array($decoded) && count($decoded) === 2 && isset($decoded['id'], $decoded['_pointsToNextItems'])
                && (is_string($decoded['id']) || is_int($decoded['id']))
                && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $decoded['id']) === 1
                && is_bool($decoded['_pointsToNextItems']), 422);
            $cursor = new Cursor(['id' => $decoded['id']], $decoded['_pointsToNextItems']);
        }

        return view('rooms.index', ['state' => $state, 'rooms' => $query->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $cursor)->withQueryString()]);
    }

    public function create(Request $request)
    {
        $this->authorizeCatalog($request);

        return view('rooms.create', $this->form($request));
    }

    public function show(Request $request, string $room)
    {
        $this->authorizeCatalog($request);

        return view('rooms.show', $this->form($request, $room));
    }

    public function store(Request $request, RoomCatalogService $service)
    {
        return $this->write($request, $service);
    }

    public function update(Request $request, string $room, RoomCatalogService $service)
    {
        return $this->write($request, $service, $room);
    }

    private function write(Request $request, RoomCatalogService $service, ?string $roomId = null)
    {
        $this->authorizeCatalog($request);
        try {
            $result = $roomId === null ? $service->create($request->user(), $request->except('_token'))
                : $service->change($request->user(), $roomId, $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
            if (! in_array($status, [409, 422], true)) {
                throw $exception;
            }
            $errors = $exception instanceof ValidationException ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];
            $request->session()->put('room_catalog_failed', ['target' => $roomId ?? 'create', 'input' => $request->except('_token'), 'errors' => $errors]);

            return response()->view($roomId === null ? 'rooms.create' : 'rooms.show', $this->form($request, $roomId), $status);
        }
        $request->session()->forget('room_catalog_failed');

        return redirect()->route('rooms.show', ['room' => $result['room_id']])
            ->with('status', $result['replayed'] ? 'Previous room command retrieved.' : 'Room catalog updated.');
    }

    private function form(Request $request, ?string $roomId = null): array
    {
        $room = $roomId === null ? null : DB::table('resources')->where('kind', 'room')->where('id', $roomId)->first();
        abort_if($roomId !== null && $room === null, 404);
        $failed = $request->session()->get('room_catalog_failed');
        if ($request->isMethod('get') && $request->boolean('fresh')) {
            $request->session()->forget('room_catalog_failed');
            $failed = null;
        }
        $useFailed = is_array($failed) && ($failed['target'] ?? null) === ($roomId ?? 'create');
        $old = $useFailed ? $failed['input'] : [];
        $value = static fn (string $key, string $default = ''): string => $useFailed
            ? (isset($old[$key]) && is_string($old[$key]) ? $old[$key] : '') : $default;
        $version = $value('expected_version', (string) ($room?->version ?? ''));

        return ['room' => $room, 'label' => $value('label', $room?->label ?? ''),
            'reason' => $value('reason'), 'idempotencyKey' => $value('idempotency_key', (string) Str::uuid()),
            'expectedVersion' => $version, 'stale' => $room !== null && $version !== (string) $room->version,
            'action' => $value('action', 'rename'), 'failure' => $useFailed ? $failed['errors'] : []];
    }

    private function authorizeCatalog(Request $request): void
    {
        abort_unless(app(CurrentAdministrativeAccess::class)->allows($request->user(), 'resource.manage'), 403);
    }
}

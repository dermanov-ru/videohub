<?php

declare(strict_types=1);

require_once __DIR__ . '/paths.php';

final class VideoProcessor
{
    public function __construct(
        private readonly string $ffmpegBinary = 'ffmpeg',
    ) {
    }

    public function convertToHls(Video $video): ConversionResult
    {
        $inputPath = public_path($video->originalPath);
        $hlsDirRelative = dirname(str_replace('\\', '/', $video->hlsPlaylistPath));
        $outputDirectory = $hlsDirRelative !== '.' && $hlsDirRelative !== ''
            ? public_path($hlsDirRelative)
            : public_path('storage/hls/' . $video->id);
        $playlistPath = $outputDirectory . DIRECTORY_SEPARATOR . 'index.m3u8';
        $segmentPattern = $outputDirectory . DIRECTORY_SEPARATOR . 'segment_%03d.ts';

        if ($inputPath === '' || !is_file($inputPath)) {
            return new ConversionResult(
                success: false,
                log: 'Original video file was not found.',
                playlistPath: null,
            );
        }

        if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0775, true) && !is_dir($outputDirectory)) {
            return new ConversionResult(
                success: false,
                log: 'Could not create HLS output directory.',
                playlistPath: null,
            );
        }

        $command = implode(' ', [
            escapeshellcmd($this->ffmpegBinary),
            '-y',
            '-i',
            escapeshellarg($inputPath),
            '-codec:v',
            'libx264',
            '-codec:a',
            'aac',
            '-hls_time',
            '10',
            '-hls_playlist_type',
            'vod',
            '-hls_segment_filename',
            escapeshellarg($segmentPattern),
            escapeshellarg($playlistPath),
        ]);

        $result = $this->run($command);
        $log = trim('$ ' . $command . PHP_EOL . $result['output']);

        return new ConversionResult(
            success: $result['exit_code'] === 0 && is_file($playlistPath),
            log: $log,
            playlistPath: is_file($playlistPath) ? $playlistPath : null,
        );
    }

    /**
     * @return array{exit_code: int, output: string}
     */
    private function run(string $command): array
    {
        $descriptorSpec = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptorSpec, $pipes);
        if (!is_resource($process)) {
            return [
                'exit_code' => 1,
                'output' => 'Could not start ffmpeg process.',
            ];
        }

        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);

        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [
            'exit_code' => is_int($exitCode) ? $exitCode : 1,
            'output' => trim($stdout . PHP_EOL . $stderr),
        ];
    }
}

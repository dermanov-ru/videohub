<?php

declare(strict_types=1);

final class VideoProcessor
{
    private string $ffmpegBinary;

    public function __construct(string $ffmpegBinary = 'ffmpeg')
    {
        $this->ffmpegBinary = $ffmpegBinary;
    }

    /**
     * @param array<string, mixed> $video
     * @return array{success: bool, log: string, playlist_path: string|null}
     */
    public function convertToHls(array $video): array
    {
        $inputPath = (string) ($video['original_absolute_path'] ?? '');
        $outputDirectory = (string) ($video['hls_absolute_directory'] ?? '');
        $playlistPath = $outputDirectory . DIRECTORY_SEPARATOR . 'index.m3u8';
        $segmentPattern = $outputDirectory . DIRECTORY_SEPARATOR . 'segment_%03d.ts';

        if ($inputPath === '' || !is_file($inputPath)) {
            return [
                'success' => false,
                'log' => 'Original video file was not found.',
                'playlist_path' => null,
            ];
        }

        if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0775, true) && !is_dir($outputDirectory)) {
            return [
                'success' => false,
                'log' => 'Could not create HLS output directory.',
                'playlist_path' => null,
            ];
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

        return [
            'success' => $result['exit_code'] === 0 && is_file($playlistPath),
            'log' => $log,
            'playlist_path' => is_file($playlistPath) ? $playlistPath : null,
        ];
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
